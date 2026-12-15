<?php

namespace Tests\Feature\Billing;

use App\Modules\Core\Billing\Billing;
use App\Modules\Core\Billing\BillingException;
use App\Modules\Core\Billing\Entitlements;
use App\Modules\Core\Billing\Mail\OverdueInvoiceMail;
use App\Modules\Core\Billing\Money;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PDOException;
use Tests\Feature\CompanyTestCase;

class SubscriptionTest extends CompanyTestCase
{
    private string $standard;

    private string $pro;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 00:00:00');
        $this->standard = (string) DB::table('plans')->where('code', 'standard')->value('id');
        $this->pro = (string) DB::table('plans')->insertGetId(['code' => 'pro', 'name' => 'Pro', 'grace_days' => 7]);
        DB::table('plan_entitlements')->insert(['plan_id' => $this->pro, 'key' => 'storage_mb', 'kind' => 'limit', 'value' => 9999]);
        $lite = (string) DB::table('plans')->insertGetId(['code' => 'lite', 'name' => 'Lite']);
        DB::table('plan_entitlements')->insert(['plan_id' => $lite, 'key' => 'storage_mb', 'kind' => 'limit', 'value' => 10]);
        foreach ([[$this->standard, '1000.00'], [$this->pro, '3000.00'], [$lite, '400.00']] as [$plan, $amount]) {
            DB::table('plan_prices')->insert(['plan_id' => $plan, 'cycle' => 'monthly', 'currency' => 'BDT', 'amount' => $amount]);
        }
        DB::table('tenants')->where('id', $this->acme)->update(['state' => 'trial', 'trial_ends_at' => '2026-12-14 00:00:00']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function billing(): Billing
    {
        return app(Billing::class);
    }

    private function state(): string
    {
        return (string) DB::table('tenants')->where('id', $this->acme)->value('state');
    }

    private function at(string $time): void
    {
        Carbon::setTestNow($time);
    }

    /** @return list<string> the states the company moved through, oldest first */
    private function path(): array
    {
        return array_values(array_map('strval', DB::table('tenant_state_changes')->where('tenant_id', $this->acme)->orderBy('id')->pluck('to_state')->all()));
    }

    private function subscription(): \stdClass
    {
        return DB::table('subscriptions')->where('tenant_id', $this->acme)->sole();
    }

    /** The first invoice, paid on the day it is issued. */
    private function start(): string
    {
        $invoice = $this->billing()->subscribe($this->acme, $this->standard, 'monthly');
        $this->billing()->recordPayment($invoice);

        return $invoice;
    }

    public function test_money_is_exact_and_shares_round_half_up(): void
    {
        $this->assertSame(10050, Money::minor('100.50'));
        $this->assertSame(-5, Money::minor('-0.05'));
        $this->assertSame('-0.05', Money::format(-5));
        $this->assertSame('1234.50', Money::format(123450));
        $this->assertSame(50000, Money::share(100000, 15, 30));
        $this->assertSame(333, Money::share(1000, 1, 3));
        $this->assertSame(1, Money::share(1, 1, 2));
        $this->assertSame(0, Money::share(1, 1, 3));
        $this->assertSame(0, Money::share(1000, -5, 30));
        $this->assertSame(1000, Money::share(1000, 99, 30));
    }

    public function test_paying_the_first_invoice_turns_a_trial_into_an_active_company_and_a_replay_changes_nothing(): void
    {
        $invoice = $this->billing()->subscribe($this->acme, $this->standard, 'monthly');
        $row = DB::table('invoices')->where('id', $invoice)->sole();

        $this->assertSame(['1000.00', 'open', 'BDT'], [$row->total, $row->status, $row->currency]);
        $this->assertSame('2026-12-08 00:00:00', substr($row->due_at, 0, 19));
        $this->assertSame('trial', $this->state());

        $this->at('2026-12-02 00:00:00');
        $this->assertTrue($this->billing()->recordPayment($invoice));
        $paid = DB::table('invoices')->where('id', $invoice)->value('paid_at');
        $this->at('2026-12-03 00:00:00');
        $this->assertFalse($this->billing()->recordPayment($invoice));

        $this->assertSame('active', $this->state());
        $this->assertSame(['active'], $this->path());
        $this->assertSame($paid, DB::table('invoices')->where('id', $invoice)->value('paid_at'));

        $this->expectException(BillingException::class);
        $this->billing()->subscribe($this->acme, $this->standard, 'monthly');
    }

    public function test_a_dearer_plan_applies_now_and_the_difference_is_invoiced_for_the_rest_of_the_period(): void
    {
        $this->start();
        $entitlements = app(Entitlements::class);
        $this->assertSame(5120, $this->in(fn () => $entitlements->limit('storage_mb')));

        // Half way: the period is 1 Dec to 1 Jan, 31 days; 15.5 days remain.
        $this->at('2026-12-16 12:00:00');
        $invoice = (string) $this->billing()->changePlan($this->acme, $this->pro);
        $lines = DB::table('invoice_lines')->where('invoice_id', $invoice)->orderBy('id')->pluck('amount', 'kind')->all();

        $this->assertSame(['proration_credit' => '-500.00', 'proration_charge' => '1500.00'], $lines);
        $this->assertSame('1000.00', DB::table('invoices')->where('id', $invoice)->value('total'));
        $this->assertSame([$this->pro, '3000.00'], [$this->subscription()->plan_id, $this->subscription()->price]);
        $this->assertSame(9999, $this->in(fn () => $entitlements->limit('storage_mb')));

        // Another change waits until this invoice is paid.
        try {
            $this->billing()->changePlan($this->acme, $this->standard);
            $this->fail('A change was accepted on top of an open invoice.');
        } catch (BillingException $e) {
            $this->assertSame('invoice_open', $e->getMessage());
        }
    }

    public function test_a_cheaper_plan_waits_for_the_next_period_and_its_price_applies_then(): void
    {
        $this->billing()->subscribe($this->acme, $this->standard, 'monthly');
        $this->billing()->recordPayment((string) DB::table('invoices')->value('id'));
        $this->billing()->changePlan($this->acme, $this->pro);
        // Not yet: only the plan changes now. Pay for the move, then ask to go cheaper.
        foreach (DB::table('invoices')->where('status', 'open')->pluck('id') as $open) {
            $this->billing()->recordPayment($open);
        }
        $lite = (string) DB::table('plans')->where('code', 'lite')->value('id');
        $this->assertNull($this->billing()->changePlan($this->acme, $lite));

        $this->assertSame([$this->pro, $lite], [$this->subscription()->plan_id, $this->subscription()->pending_plan_id]);

        // The invoice for the next period is at the cheaper price, and the plan changes only when it is paid and the period is over.
        $this->at('2026-12-26 00:00:00');
        $this->billing()->evaluate($this->acme);
        $renewal = DB::table('invoices')->where('kind', 'subscription')->where('period_start', '2027-01-01 00:00:00')->sole();
        $this->assertSame('400.00', $renewal->total);
        $this->assertSame($this->pro, $this->subscription()->plan_id);

        $this->billing()->recordPayment($renewal->id);
        // Paid early: the plan still changes only when the period is over.
        $this->assertNotSame($lite, $this->subscription()->plan_id);
        $this->at('2027-01-01 00:00:00');
        $this->billing()->evaluate($this->acme);

        $row = $this->subscription();
        $this->assertSame([$lite, null, '400.00', '2027-01-01 00:00:00', '2027-02-01 00:00:00'], [
            $row->plan_id, $row->pending_plan_id, $row->price, substr($row->period_start, 0, 19), substr($row->period_end, 0, 19),
        ]);
        $this->assertSame(10, $this->in(fn () => app(Entitlements::class)->limit('storage_mb')));
    }

    public function test_the_next_invoice_comes_once_a_week_ahead_and_a_late_payment_still_starts_the_next_period(): void
    {
        $this->start();

        $this->at('2026-12-24 00:00:00');
        $this->billing()->evaluate($this->acme);
        $this->assertSame(1, DB::table('invoices')->where('kind', 'subscription')->count());

        $this->at('2026-12-25 00:00:00');
        $this->billing()->evaluate($this->acme);
        $this->billing()->evaluate($this->acme);
        $this->billing()->run();
        $renewal = DB::table('invoices')->where('period_start', '2027-01-01 00:00:00')->get();
        $this->assertCount(1, $renewal);
        $this->assertSame('2027-01-01 00:00:00', substr($renewal[0]->due_at, 0, 19));

        // Paid three days after it was due: the period still runs from the old end.
        $this->at('2027-01-04 00:00:00');
        $this->billing()->recordPayment($renewal[0]->id);
        $this->assertSame(['2027-01-01 00:00:00', '2027-02-01 00:00:00'], [
            substr($this->subscription()->period_start, 0, 19), substr($this->subscription()->period_end, 0, 19),
        ]);
        $this->assertSame('active', $this->state());
    }

    public function test_an_unpaid_company_moves_forward_one_step_at_a_time_and_a_payment_brings_it_back(): void
    {
        $invoice = $this->billing()->subscribe($this->acme, $this->standard, 'monthly');
        // Due 8 Dec. Past due, 3 days, grace 7 days: suspended from 18 Dec.
        foreach (['2026-12-07 23:59:59' => 'trial', '2026-12-08 00:00:00' => 'past_due', '2026-12-10 23:59:59' => 'past_due',
            '2026-12-11 00:00:00' => 'grace', '2026-12-17 23:59:59' => 'grace', '2026-12-18 00:00:00' => 'suspended'] as $time => $state) {
            $this->at($time);
            $this->billing()->run();
            $this->assertSame($state, $this->state(), $time);
        }
        $this->assertSame(['past_due', 'grace', 'suspended'], $this->path());

        $this->at('2026-12-19 00:00:00');
        $this->billing()->recordPayment($invoice);
        $this->assertSame('active', $this->state());
        $this->assertSame(['past_due', 'grace', 'suspended', 'active'], $this->path());

        $change = DB::table('tenant_state_changes')->where('to_state', 'grace')->sole();
        $this->assertSame(['past_due', 'system'], [$change->from_state, $change->actor_type]);
    }

    public function test_after_a_long_gap_every_step_is_still_taken_and_logged_and_suspension_ends_in_cancellation(): void
    {
        $this->billing()->subscribe($this->acme, $this->standard, 'monthly');

        $this->at('2026-12-30 00:00:00');
        $this->billing()->run();
        $this->assertSame(['past_due', 'grace', 'suspended'], $this->path());

        // Suspended on the 30th: cancelled 30 days later, with the subscription.
        $this->at('2027-01-28 23:59:59');
        $this->billing()->run();
        $this->assertSame('suspended', $this->state());
        $this->at('2027-01-29 00:00:00');
        $this->billing()->run();
        $this->billing()->run();
        $this->assertSame('cancelled', $this->state());
        $this->assertSame(['past_due', 'grace', 'suspended', 'cancelled'], $this->path());
        $this->assertNotNull($this->subscription()->ended_at);
    }

    public function test_a_trial_that_runs_out_without_a_subscription_is_treated_as_unpaid(): void
    {
        $this->at('2026-12-13 23:00:00');
        $this->billing()->run();
        $this->assertSame('trial', $this->state());

        $this->at('2026-12-14 00:00:00');
        $this->billing()->run();
        $this->assertSame('past_due', $this->state());

        $this->at('2026-12-25 00:00:00');
        $this->billing()->run();
        $this->assertSame('suspended', $this->state());
    }

    public function test_the_owners_get_one_reminder_per_step_and_nothing_once_paid(): void
    {
        Mail::fake();
        $invoice = $this->billing()->subscribe($this->acme, $this->standard, 'monthly');

        $this->at('2026-12-07 00:00:00');
        $this->billing()->run();
        Mail::assertNothingSent();

        $this->at('2026-12-08 00:00:00');
        $this->billing()->run();
        $this->billing()->run();
        Mail::assertSent(OverdueInvoiceMail::class, 1);
        Mail::assertSent(OverdueInvoiceMail::class, fn (OverdueInvoiceMail $mail) => $mail->hasTo('owner@acme.test') && $mail->amount === '1000.00');

        $this->at('2026-12-11 00:00:00');
        $this->billing()->run();
        Mail::assertSent(OverdueInvoiceMail::class, 2);

        // A long outage sends only the latest step, once.
        $this->at('2026-12-30 00:00:00');
        $this->billing()->run();
        $this->billing()->run();
        Mail::assertSent(OverdueInvoiceMail::class, 3);

        // Paid: the first invoice sends nothing more. The next one is not due until 1 January.
        $this->billing()->recordPayment($invoice);
        $this->at('2026-12-31 00:00:00');
        $this->billing()->run();
        Mail::assertSent(OverdueInvoiceMail::class, 3);
    }

    public function test_cancelling_ends_the_subscription_at_the_end_of_the_period_and_voids_the_next_invoice(): void
    {
        $this->start();
        $this->at('2026-12-26 00:00:00');
        $this->billing()->evaluate($this->acme);
        $this->assertSame(1, DB::table('invoices')->where('status', 'open')->count());

        $this->billing()->cancel($this->acme);
        $this->assertSame(1, DB::table('invoices')->where('status', 'void')->count());
        $this->billing()->evaluate($this->acme);
        $this->assertSame(0, DB::table('invoices')->where('status', 'open')->count());
        $this->assertSame('active', $this->state());

        $this->at('2027-01-01 00:00:00');
        $this->billing()->run();
        $this->assertSame('cancelled', $this->state());
        $this->assertNotNull($this->subscription()->ended_at);
    }

    public function test_a_voided_invoice_cannot_be_paid_and_a_missing_price_is_reported(): void
    {
        $invoice = $this->billing()->subscribe($this->acme, $this->standard, 'monthly');
        $this->billing()->cancel($this->acme);
        DB::table('invoices')->where('id', $invoice)->update(['status' => 'void', 'voided_at' => now()]);

        try {
            $this->billing()->recordPayment($invoice);
            $this->fail('A voided invoice took a payment.');
        } catch (BillingException $e) {
            $this->assertSame('void', $e->getMessage());
        }

        $other = $this->company('other');
        DB::table('tenants')->where('id', $other)->update(['state' => 'trial', 'currency_code' => 'USD']);
        $this->expectExceptionMessage('no_price');
        $this->billing()->subscribe($other, $this->standard, 'monthly');
    }

    public function test_the_database_refuses_to_change_an_issued_invoice(): void
    {
        $invoice = $this->billing()->subscribe($this->acme, $this->standard, 'monthly');
        $line = DB::table('invoice_lines')->where('invoice_id', $invoice)->value('id');

        foreach ([
            fn () => DB::table('invoices')->where('id', $invoice)->update(['total' => '1.00']),
            fn () => DB::table('invoices')->where('id', $invoice)->update(['due_at' => '2030-01-01']),
            fn () => DB::table('invoices')->where('id', $invoice)->delete(),
            fn () => DB::table('invoice_lines')->where('id', $line)->update(['amount' => '1.00']),
            fn () => DB::table('invoice_lines')->where('id', $line)->delete(),
            // A line that makes the invoice not add up, found when the transaction ends.
            fn () => DB::transaction(fn () => DB::table('invoice_lines')->insert(['invoice_id' => (string) DB::table('invoices')->insertGetId([
                'tenant_id' => $this->acme, 'subscription_id' => $this->subscription()->id, 'kind' => 'proration', 'currency' => 'BDT',
                'total' => '5.00', 'period_start' => now(), 'period_end' => now()->addDay(), 'due_at' => now(),
            ]), 'kind' => 'plan', 'description' => 'x', 'amount' => '4.00'])),
        ] as $change) {
            try {
                DB::transaction($change);
                $this->fail('The database accepted the change.');
            } catch (PDOException) {
                $this->addToAssertionCount(1);
            }
        }

        // Only the status may move, once.
        DB::table('invoices')->where('id', $invoice)->update(['status' => 'paid', 'paid_at' => now()]);
        $this->expectException(QueryException::class);
        DB::table('invoices')->where('id', $invoice)->update(['status' => 'open', 'paid_at' => null]);
    }

    public function test_a_suspended_company_can_be_read_but_not_changed(): void
    {
        $token = $this->owner()['token'];
        $this->as($token, 'POST', '/roles', ['name' => 'Early', 'permissions' => []])->assertStatus(201);

        DB::table('tenants')->where('id', $this->acme)->update(['state' => 'suspended']);
        $this->as($token, 'GET', '/roles')->assertOk();
        $this->as($token, 'POST', '/roles', ['name' => 'Late', 'permissions' => []])->assertForbidden()->assertJsonPath('code', 'suspended');
        $this->as($token, 'DELETE', '/me/sessions')->assertForbidden()->assertJsonPath('code', 'suspended');

        DB::table('tenants')->where('id', $this->acme)->update(['state' => 'active']);
        $this->as($token, 'POST', '/roles', ['name' => 'Back', 'permissions' => []])->assertStatus(201);
    }

    public function test_a_plan_without_a_price_does_not_stop_an_unpaid_company_moving_along(): void
    {
        $this->start();
        DB::table('plan_prices')->where('plan_id', $this->standard)->delete();

        $this->at('2027-01-20 00:00:00');
        try {
            $this->billing()->evaluate($this->acme);
            $this->fail('The missing price was not reported.');
        } catch (BillingException $e) {
            $this->assertSame('no_price', $e->getMessage());
        }

        // No renewal could be issued, so nothing is due: the company stays active, and no step was skipped silently.
        $this->assertSame('active', $this->state());
        $this->assertSame(0, DB::table('invoices')->where('status', 'open')->count());
    }

    public function test_no_plan_change_once_the_next_period_is_invoiced_even_if_it_is_paid(): void
    {
        $this->start();
        $this->at('2026-12-26 00:00:00');
        $this->billing()->evaluate($this->acme);
        $renewal = (string) DB::table('invoices')->where('status', 'open')->value('id');
        $this->billing()->recordPayment($renewal);

        // Paid at 1000.00 for the next period: an upgrade now would start it at the old price on the dearer plan.
        foreach ([$this->pro, (string) DB::table('plans')->where('code', 'lite')->value('id'), $this->standard] as $plan) {
            try {
                $this->billing()->changePlan($this->acme, $plan);
                $this->fail('A change was accepted after the next period was invoiced.');
            } catch (BillingException $e) {
                $this->assertSame('next_period_billed', $e->getMessage());
            }
        }

        // After the new period starts, it can be done.
        $this->at('2027-01-01 00:00:00');
        $this->billing()->evaluate($this->acme);
        $this->assertNotNull($this->billing()->changePlan($this->acme, $this->pro));
    }
}
