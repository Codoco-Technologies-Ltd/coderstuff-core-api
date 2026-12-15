<?php

namespace App\Modules\Core\Billing;

use App\Modules\Core\Tenancy\Tenancy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * What this company's plan and add-ons allow. A company with no plan is allowed nothing.
 *
 * The answer is kept in the company's cache and cleared by `assignPlan` and `setAddOn`: anything else that changes a
 * plan, its entitlements or an add-on must call `forget`, or companies see the old answer for up to ten minutes.
 */
class Entitlements
{
    private const SECONDS = 600;

    public function __construct(private readonly Tenancy $tenancy) {}

    public function allows(string $feature): bool
    {
        return in_array($feature, $this->current()['features'], true);
    }

    /** @return int|null null is unlimited; a limit the plan does not mention is 0 */
    public function limit(string $key): ?int
    {
        $limits = $this->current()['limits'];

        return array_key_exists($key, $limits) ? $limits[$key] : 0;
    }

    /** Whether a total of `$wanted` (in the limit's own unit) is within the limit. */
    public function fits(string $key, int $wanted): bool
    {
        $limit = $this->limit($key);

        return $limit === null || $wanted <= $limit;
    }

    /** @return array{features: list<string>, limits: array<string, int|null>} */
    public function current(): array
    {
        $tenant = $this->tenancy->id() ?? throw new RuntimeException('Entitlements are asked for inside a company.');

        // The company's cache scope keeps one company's answer from another's.
        /** @var array{features: list<string>, limits: array<string, int|null>} */
        return Cache::remember('entitlements', self::SECONDS, fn (): array => $this->load($tenant));
    }

    public function assignPlan(string $tenant, string $plan): void
    {
        DB::connection('pgsql')->table('tenants')->where('id', $tenant)->update(['plan_id' => $plan, 'updated_at' => now()]);
        $this->forget($tenant);
    }

    /** A quantity of 0 removes the add-on. */
    public function setAddOn(string $tenant, string $addOn, int $quantity): void
    {
        $table = DB::connection('pgsql')->table('tenant_add_ons');

        $quantity <= 0
            ? $table->where('tenant_id', $tenant)->where('add_on_id', $addOn)->delete()
            : $table->upsert([['tenant_id' => $tenant, 'add_on_id' => $addOn, 'quantity' => $quantity]], ['tenant_id', 'add_on_id'], ['quantity']);

        $this->forget($tenant);
    }

    public function forget(string $tenant): void
    {
        // A company that is not set up yet has nothing cached, and cannot be entered.
        $served = DB::connection('pgsql')->table('tenants')->where('id', $tenant)->whereIn('state', Tenancy::WORKABLE_STATES)->exists();

        if (! $served) {
            return;
        }

        $this->tenancy->run($tenant, function (): void {
            Cache::forget('entitlements');
        });
    }

    /** @return array{features: list<string>, limits: array<string, int|null>} */
    private function load(string $tenant): array
    {
        $central = DB::connection('pgsql');
        $plan = $central->table('tenants')->where('id', $tenant)->value('plan_id');
        $features = [];
        $limits = [];

        foreach ($central->table('plan_entitlements')->where('plan_id', $plan)->get(['key', 'kind', 'value']) as $row) {
            $row->kind === 'feature' ? $features[] = $row->key : $limits[$row->key] = $row->value === null ? null : (int) $row->value;
        }

        $bought = $central->table('tenant_add_ons')->join('add_ons', 'add_ons.id', '=', 'tenant_add_ons.add_on_id')
            ->where('tenant_add_ons.tenant_id', $tenant)->get(['add_ons.key', 'add_ons.kind', 'add_ons.amount', 'tenant_add_ons.quantity']);

        foreach ($bought as $row) {
            if ($row->kind === 'feature') {
                $features[] = $row->key;

                continue;
            }

            // Unlimited stays unlimited.
            if (! array_key_exists($row->key, $limits) || $limits[$row->key] !== null) {
                $limits[$row->key] = ($limits[$row->key] ?? 0) + (int) $row->amount * (int) $row->quantity;
            }
        }

        return ['features' => array_values(array_unique($features)), 'limits' => $limits];
    }
}
