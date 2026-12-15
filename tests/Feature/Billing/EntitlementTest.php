<?php

namespace Tests\Feature\Billing;

use App\Modules\Core\Billing\Entitlements;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Feature\CompanyTestCase;

class EntitlementTest extends CompanyTestCase
{
    /** @param  array<string, int|null|true>  $items a feature is true; a limit is its number, null for unlimited */
    private function plan(string $code, array $items): string
    {
        $plan = (string) DB::table('plans')->insertGetId(['code' => $code, 'name' => $code]);

        foreach ($items as $key => $value) {
            DB::table('plan_entitlements')->insert([
                'plan_id' => $plan, 'key' => $key, 'kind' => $value === true ? 'feature' : 'limit', 'value' => $value === true ? null : $value,
            ]);
        }

        return $plan;
    }

    private function addOn(string $code, string $key, ?int $amount): string
    {
        return (string) DB::table('add_ons')->insertGetId([
            'code' => $code, 'name' => $code, 'key' => $key, 'kind' => $amount === null ? 'feature' : 'limit', 'amount' => $amount,
        ]);
    }

    private function entitlements(): Entitlements
    {
        return app(Entitlements::class);
    }

    public function test_a_company_gets_what_its_plan_and_add_ons_give_and_nothing_else(): void
    {
        $plan = $this->plan('small', ['forms' => true, 'storage_mb' => 100, 'users' => null]);
        $this->entitlements()->assignPlan($this->acme, $plan);

        $this->in(function (): void {
            $this->assertTrue($this->entitlements()->allows('forms'));
            $this->assertSame(100, $this->entitlements()->limit('storage_mb'));
            $this->assertNull($this->entitlements()->limit('users'));
            // Not in the plan: none.
            $this->assertSame(0, $this->entitlements()->limit('devices'));
            $this->assertFalse($this->entitlements()->fits('devices', 1));
            $this->assertTrue($this->entitlements()->fits('storage_mb', 100));
            $this->assertFalse($this->entitlements()->fits('storage_mb', 101));
            $this->assertTrue($this->entitlements()->fits('users', 1_000_000));
        });

        $this->entitlements()->setAddOn($this->acme, $this->addOn('storage-50', 'storage_mb', 50), 2);
        $this->entitlements()->setAddOn($this->acme, $this->addOn('more-users', 'users', 10), 1);
        $this->entitlements()->setAddOn($this->acme, $this->addOn('device-pack', 'devices', 5), 1);
        $this->entitlements()->setAddOn($this->acme, $this->addOn('ai', 'ai_credit', 1000), 1);

        $this->in(function (): void {
            $this->assertSame(200, $this->entitlements()->limit('storage_mb'));
            $this->assertNull($this->entitlements()->limit('users'));
            $this->assertSame(5, $this->entitlements()->limit('devices'));
        });

        $this->entitlements()->setAddOn($this->acme, (string) DB::table('add_ons')->where('code', 'storage-50')->value('id'), 0);
        $this->assertSame(100, $this->in(fn () => $this->entitlements()->limit('storage_mb')));
    }

    public function test_a_company_without_a_plan_is_allowed_nothing_and_each_company_has_its_own_answer(): void
    {
        $other = $this->company('other');
        DB::table('tenants')->where('id', $other)->update(['plan_id' => null]);
        $this->entitlements()->forget($other);

        $this->assertSame([], $this->in(fn () => $this->entitlements()->current()['features'], $other));
        $this->assertSame(0, $this->in(fn () => $this->entitlements()->limit('storage_mb'), $other));
        $this->assertTrue($this->in(fn () => $this->entitlements()->allows('forms')));
    }

    public function test_a_feature_the_plan_lacks_is_refused_and_a_change_applies_at_once(): void
    {
        $member = $this->member('admin')['token'];
        $this->as($member, 'GET', '/forms')->assertOk();
        $this->as($member, 'GET', '/entitlements')->assertOk()->assertJsonPath('features', ['forms'])->assertJsonPath('limits.storage_mb', 5120);

        $this->entitlements()->assignPlan($this->acme, $this->plan('bare', ['users' => 5]));
        $this->as($member, 'GET', '/forms')->assertForbidden()->assertJsonPath('code', 'not_entitled');
        $this->as($member, 'POST', '/forms', ['title' => 'x', 'fields' => []])->assertForbidden();
        $this->as($member, 'GET', '/entitlements')->assertOk()->assertJsonPath('features', []);

        $this->entitlements()->setAddOn($this->acme, $this->addOn('forms-pack', 'forms', null), 1);
        $this->as($member, 'GET', '/forms')->assertOk();
    }

    public function test_a_plan_can_be_given_to_a_company_still_under_review(): void
    {
        $tenant = (string) DB::table('tenants')->insertGetId([
            'slug' => 'later', 'name' => 'later', 'state' => 'on_review', 'country_code' => 'BD', 'currency_code' => 'BDT',
            'timezone' => 'Asia/Dhaka', 'locale' => 'en',
        ]);

        $this->entitlements()->assignPlan($tenant, $this->plan('review', ['forms' => true]));

        $this->assertNotNull(DB::table('tenants')->where('id', $tenant)->value('plan_id'));
    }

    public function test_the_database_keeps_features_and_limits_apart(): void
    {
        $plan = (string) DB::table('plans')->insertGetId(['code' => 'odd', 'name' => 'odd']);

        // A feature with a number, a limit named as a feature, and an add-on that mixes the two.
        foreach ([
            fn () => DB::table('plan_entitlements')->insert(['plan_id' => $plan, 'key' => 'forms', 'kind' => 'feature', 'value' => 5]),
            fn () => DB::table('plan_entitlements')->insert(['plan_id' => $plan, 'key' => 'storage_mb', 'kind' => 'feature', 'value' => null]),
            fn () => DB::table('add_ons')->insert(['code' => 'a', 'name' => 'a', 'key' => 'forms', 'kind' => 'feature', 'amount' => 3]),
            fn () => DB::table('add_ons')->insert(['code' => 'b', 'name' => 'b', 'key' => 'users', 'kind' => 'limit', 'amount' => null]),
        ] as $write) {
            try {
                DB::transaction($write);
                $this->fail('The database accepted it.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
