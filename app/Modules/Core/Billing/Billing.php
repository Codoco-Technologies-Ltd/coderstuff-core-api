<?php

namespace App\Modules\Core\Billing;

use App\Modules\Core\Billing\Mail\OverdueInvoiceMail;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * A company's subscription and what follows from paying or not paying. Time is `now()`, in UTC, and every move is
 * made by `evaluate`, which is safe to run again and again: payments, the hourly run and a change of plan all end there.
 *
 * Company state, in order: trial or active, then past_due (full access), grace (full access), suspended (read-only),
 * cancelled. A state only moves forward on its own; a payment moves it back to active.
 */
class Billing
{
    /** The states this service moves a company between. */
    private const LADDER = ['trial', 'active', 'past_due', 'grace', 'suspended'];

    public function __construct(private readonly Entitlements $entitlements) {}

    private function db(): Connection
    {
        return DB::connection('pgsql');
    }

    /** Starts the subscription and issues its first invoice. The plan applies at once; the company turns active when paid. */
    public function subscribe(string $tenant, string $plan, string $cycle): string
    {
        $now = now()->toImmutable();

        $invoice = $this->db()->transaction(function () use ($tenant, $plan, $cycle, $now): string {
            $company = $this->db()->table('tenants')->where('id', $tenant)->lockForUpdate()->first(['state', 'currency_code']);

            if ($company === null || ! in_array($company->state, ['trial', 'active'], true)) {
                throw new BillingException('not_billable');
            }

            if ($this->db()->table('subscriptions')->where('tenant_id', $tenant)->exists()) {
                throw new BillingException('already_subscribed');
            }

            $price = $this->price($plan, $cycle, $company->currency_code);
            $end = $this->after($now, $cycle);
            $subscription = (string) $this->db()->table('subscriptions')->insertGetId([
                'tenant_id' => $tenant, 'plan_id' => $plan, 'cycle' => $cycle, 'currency' => $company->currency_code,
                'price' => $price, 'period_start' => $now, 'period_end' => $end,
            ]);

            return $this->issue($tenant, $subscription, 'subscription', $company->currency_code, $now, $end,
                $now->addDays(config('billing.first_due_days')), [['plan', $this->planName($plan)." ({$cycle})", Money::minor($price)]]);
        });

        $this->entitlements->assignPlan($tenant, $plan);

        return $invoice;
    }

    /**
     * A dearer plan applies now, for the rest of the period, and the difference is invoiced. A cheaper or equal one
     * applies when the period ends. Returns the invoice for the difference, if any.
     */
    public function changePlan(string $tenant, string $plan): ?string
    {
        $now = now()->toImmutable();
        $upgraded = false;

        $invoice = $this->db()->transaction(function () use ($tenant, $plan, $now, &$upgraded): ?string {
            $sub = $this->subscription($tenant);

            if ($sub->cancel_at_period_end) {
                throw new BillingException('ending');
            }

            // Closing the period's account first keeps a change from being invoiced on top of an unpaid invoice.
            if ($this->db()->table('invoices')->where('subscription_id', $sub->id)->where('status', 'open')->exists()) {
                throw new BillingException('invoice_open');
            }

            // The next period is already invoiced, paid or not, at the plan then chosen: changing now would start it at the wrong price.
            if ($this->db()->table('invoices')->where('subscription_id', $sub->id)->where('kind', 'subscription')
                ->where('status', '<>', 'void')->where('period_start', '>=', $sub->period_end)->exists()) {
                throw new BillingException('next_period_billed');
            }

            if ($plan === $sub->plan_id) {
                $this->db()->table('subscriptions')->where('id', $sub->id)->update(['pending_plan_id' => null, 'updated_at' => $now]);

                return null;
            }

            $start = CarbonImmutable::parse($sub->period_start);
            $end = CarbonImmutable::parse($sub->period_end);

            if ($now >= $end) {
                throw new BillingException('period_over');
            }

            $new = $this->price($plan, $sub->cycle, $sub->currency);

            if (Money::minor($new) <= Money::minor($sub->price)) {
                $this->db()->table('subscriptions')->where('id', $sub->id)->update(['pending_plan_id' => $plan, 'updated_at' => $now]);

                return null;
            }

            $total = (int) $end->diffInSeconds($start, true);
            $left = (int) $end->diffInSeconds($now, true);
            $credit = Money::share(Money::minor($sub->price), $left, $total);
            $charge = Money::share(Money::minor($new), $left, $total);
            $this->db()->table('subscriptions')->where('id', $sub->id)->update([
                'plan_id' => $plan, 'pending_plan_id' => null, 'price' => $new, 'updated_at' => $now,
            ]);
            $upgraded = true;

            return $charge === $credit ? null : $this->issue($tenant, $sub->id, 'proration', $sub->currency, $now, $end,
                $now->addDays(config('billing.first_due_days')), [
                    ['proration_credit', 'Unused time on '.$this->planName($sub->plan_id), -$credit],
                    ['proration_charge', 'Rest of period on '.$this->planName($plan), $charge],
                ]);
        });

        if ($upgraded) {
            $this->entitlements->assignPlan($tenant, $plan);
        }

        return $invoice;
    }

    /** Ends the subscription when the period ends. The next period's invoice, if issued, is voided. */
    public function cancel(string $tenant): void
    {
        $this->db()->transaction(function () use ($tenant): void {
            $sub = $this->subscription($tenant);
            $now = now();
            $this->db()->table('subscriptions')->where('id', $sub->id)->update(['cancel_at_period_end' => true, 'updated_at' => $now]);
            $this->db()->table('invoices')->where('subscription_id', $sub->id)->where('kind', 'subscription')
                ->where('status', 'open')->where('period_start', '>=', $sub->period_end)
                ->update(['status' => 'void', 'voided_at' => $now]);
        });
    }

    /**
     * Records a payment. Safe to replay: a paid invoice stays as it was and nothing else happens. A voided invoice
     * cannot be paid; that money is a refund.
     *
     * @return bool whether this call was the one that recorded it
     */
    public function recordPayment(string $invoice): bool
    {
        $tenant = $this->db()->transaction(function () use ($invoice): ?string {
            $found = $this->db()->table('invoices')->where('id', $invoice)->lockForUpdate()->first(['tenant_id', 'status']);

            if ($found === null) {
                throw new BillingException('no_invoice');
            }

            if ($found->status === 'paid') {
                return null;
            }

            if ($found->status === 'void') {
                throw new BillingException('void');
            }

            $this->db()->table('invoices')->where('id', $invoice)->update(['status' => 'paid', 'paid_at' => now()]);

            return $found->tenant_id;
        });

        if ($tenant === null) {
            return false;
        }

        $this->evaluate($tenant);

        return true;
    }

    /** Every company that can be billed. One failing does not stop the rest. */
    public function run(): int
    {
        $failed = 0;

        foreach ($this->db()->table('tenants')->whereIn('state', self::LADDER)->pluck('id') as $tenant) {
            try {
                $this->evaluate((string) $tenant);
            } catch (Throwable $e) {
                $failed++;
                report($e);
            }
        }

        return $failed;
    }

    public function evaluate(string $tenant): void
    {
        $sub = $this->db()->table('subscriptions')->where('tenant_id', $tenant)->whereNull('ended_at')->value('id');
        $failure = null;

        // One step failing, such as a plan with no price, must not keep an unpaid company from moving along.
        foreach ([
            fn () => $sub !== null ? $this->issueRenewal((string) $sub) : null,
            fn () => $sub !== null ? $this->roll((string) $sub) : null,
            fn () => $this->ladder($tenant),
            fn () => $this->remind($tenant),
        ] as $step) {
            try {
                $step();
            } catch (Throwable $e) {
                $failure ??= $e;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    private function issueRenewal(string $id): void
    {
        $now = now()->toImmutable();

        $this->db()->transaction(function () use ($id, $now): void {
            $sub = $this->db()->table('subscriptions')->where('id', $id)->lockForUpdate()->sole();
            $end = CarbonImmutable::parse($sub->period_end);

            if ($sub->ended_at !== null || $sub->cancel_at_period_end || $now < $end->subDays(config('billing.invoice_lead_days'))) {
                return;
            }

            if ($this->db()->table('invoices')->where('subscription_id', $id)->where('kind', 'subscription')->where('period_start', $sub->period_end)->exists()) {
                return;
            }

            $plan = $sub->pending_plan_id ?? $sub->plan_id;
            $price = $this->price($plan, $sub->cycle, $sub->currency);
            $next = $this->after($end, $sub->cycle);
            $this->issue($sub->tenant_id, $id, 'subscription', $sub->currency, $end, $next, $end,
                [['plan', $this->planName($plan)." ({$sub->cycle})", Money::minor($price)]]);
        });
    }

    /** Starts the next period once it is paid and the old one is over, or ends a cancelled subscription. */
    private function roll(string $id): void
    {
        $now = now()->toImmutable();
        $plan = null;
        $tenant = null;

        $this->db()->transaction(function () use ($id, $now, &$plan, &$tenant): void {
            $sub = $this->db()->table('subscriptions')->where('id', $id)->lockForUpdate()->sole();

            if ($sub->ended_at !== null || $now < CarbonImmutable::parse($sub->period_end)) {
                return;
            }

            if ($sub->cancel_at_period_end) {
                $this->db()->table('subscriptions')->where('id', $id)->update(['ended_at' => $now, 'updated_at' => $now]);
                $this->cancelCompany($sub->tenant_id, 'Subscription ended at the end of its period.', $now);

                return;
            }

            $renewal = $this->db()->table('invoices')->where('subscription_id', $id)->where('kind', 'subscription')
                ->where('period_start', $sub->period_end)->where('status', 'paid')->first(['total', 'period_end']);

            if ($renewal === null) {
                return;
            }

            $next = $sub->pending_plan_id ?? $sub->plan_id;
            $this->db()->table('subscriptions')->where('id', $id)->update([
                'plan_id' => $next, 'pending_plan_id' => null, 'price' => $renewal->total,
                'period_start' => $sub->period_end, 'period_end' => $renewal->period_end, 'updated_at' => $now,
            ]);
            $plan = $next === $sub->plan_id ? null : $next;
            $tenant = $sub->tenant_id;
        });

        if ($plan !== null) {
            $this->entitlements->assignPlan($tenant, $plan);
        }
    }

    /** Moves the company forward along trial/active → past_due → grace → suspended → cancelled, or back to active when paid. */
    private function ladder(string $tenant): void
    {
        $now = now()->toImmutable();

        $this->db()->transaction(function () use ($tenant, $now): void {
            $company = $this->db()->table('tenants')->where('id', $tenant)->lockForUpdate()->first(['state', 'trial_ends_at', 'plan_id']);

            if ($company === null || ! in_array($company->state, self::LADDER, true)) {
                return;
            }

            $paid = $this->db()->table('invoices')->where('tenant_id', $tenant)->where('status', 'paid')->exists();
            $open = $this->db()->table('invoices')->where('tenant_id', $tenant)->where('status', 'open');
            $overdue = (clone $open)->where('due_at', '<=', $now)->min('due_at');
            $trialEnds = $company->trial_ends_at === null ? null : CarbonImmutable::parse($company->trial_ends_at);

            // An unpaid trial that has run out is overdue from its end, unless an invoice is open.
            $since = $overdue !== null ? CarbonImmutable::parse($overdue)
                : (! $paid && $trialEnds !== null && $trialEnds <= $now && ! $open->exists() ? $trialEnds : null);

            if ($since === null) {
                if ($paid && $company->state !== 'active') {
                    $this->move($tenant, $company->state, 'active', 'Payment received.', $now);
                }

                return;
            }

            $grace = $company->plan_id === null ? config('billing.grace_days_default')
                : ($this->db()->table('plans')->where('id', $company->plan_id)->value('grace_days') ?? config('billing.grace_days_default'));
            $pastDue = $since->addDays(config('billing.past_due_days'));
            $suspend = $pastDue->addDays((int) $grace);
            $target = $now >= $suspend ? 3 : ($now >= $pastDue ? 2 : 1);
            $names = [1 => 'past_due', 2 => 'grace', 3 => 'suspended'];
            $state = $company->state;

            for ($rung = $this->rung($state) + 1; $rung <= $target; $rung++) {
                $this->move($tenant, $state, $names[$rung], 'Invoice unpaid since '.$since->toDateString().'.', $now);
                $state = $names[$rung];
            }

            if ($state === 'suspended') {
                $at = $this->db()->table('tenant_state_changes')->where('tenant_id', $tenant)->where('to_state', 'suspended')->max('created_at');

                if ($at !== null && $now >= CarbonImmutable::parse($at)->addDays(config('billing.suspended_days'))) {
                    $this->db()->table('subscriptions')->where('tenant_id', $tenant)->whereNull('ended_at')->update(['ended_at' => $now, 'updated_at' => $now]);
                    $this->cancelCompany($tenant, 'Suspended and still unpaid.', $now);
                }
            }
        });
    }

    private function rung(string $state): int
    {
        return match ($state) {
            'past_due' => 1,
            'grace' => 2,
            'suspended' => 3,
            default => 0,
        };
    }

    /** One reminder per overdue invoice at each step; after a gap only the latest step is sent. */
    private function remind(string $tenant): void
    {
        $now = now()->toImmutable();
        $steps = config('billing.dunning_days');
        $due = $this->db()->table('invoices')->where('tenant_id', $tenant)->where('status', 'open')->where('due_at', '<=', $now)
            ->get(['id', 'number', 'total', 'currency', 'due_at']);

        foreach ($due as $invoice) {
            $since = CarbonImmutable::parse($invoice->due_at);
            $reached = null;

            foreach ($steps as $index => $days) {
                if ($now >= $since->addDays($days)) {
                    $reached = $index;
                }
            }

            $sent = $this->db()->table('dunning_notices')->where('invoice_id', $invoice->id)->max('step');

            if ($reached === null || ($sent !== null && $sent >= $reached)) {
                continue;
            }

            // Recorded first: a mail that fails is not sent twice, and a reminder is not worth a duplicate.
            $new = $this->db()->table('dunning_notices')->insertOrIgnore(['invoice_id' => $invoice->id, 'step' => $reached]);

            if ($new === 0) {
                continue;
            }

            $owners = $this->db()->table('memberships')->join('accounts', 'accounts.id', '=', 'memberships.account_id')
                ->where('memberships.tenant_id', $tenant)->where('memberships.is_owner', true)->where('memberships.status', 'active')
                ->selectRaw('coalesce(memberships.login_email, accounts.email) as email')->pluck('email')->filter()->unique()->all();
            $company = (string) $this->db()->table('tenants')->where('id', $tenant)->value('name');

            try {
                if ($owners !== []) {
                    Mail::to($owners)->send(new OverdueInvoiceMail($company, $invoice->number, $invoice->total, $invoice->currency, $since->toDateString()));
                }
            } catch (Throwable $e) {
                // Not sent, and not tried again: the next step's reminder comes in a few days.
                report($e);
            }
        }
    }

    private function cancelCompany(string $tenant, string $reason, CarbonImmutable $now): void
    {
        $state = (string) $this->db()->table('tenants')->where('id', $tenant)->value('state');

        if ($state !== 'cancelled') {
            $this->move($tenant, $state, 'cancelled', $reason, $now);
        }
    }

    /** Only from the state the caller saw, so two runs cannot both move it, and the move is logged with it. */
    private function move(string $tenant, string $from, string $to, string $reason, CarbonImmutable $now): void
    {
        $moved = $this->db()->table('tenants')->where('id', $tenant)->where('state', $from)->update(['state' => $to, 'updated_at' => $now]);

        if ($moved === 1) {
            $this->db()->table('tenant_state_changes')->insert([
                'tenant_id' => $tenant, 'from_state' => $from, 'to_state' => $to, 'actor_type' => 'system', 'reason' => $reason, 'created_at' => $now,
            ]);
        }
    }

    /**
     * @param  list<array{0: string, 1: string, 2: int}>  $lines  kind, description, amount in minor units
     */
    private function issue(string $tenant, string $subscription, string $kind, string $currency, CarbonImmutable $start, CarbonImmutable $end, CarbonImmutable $due, array $lines): string
    {
        $invoice = (string) $this->db()->table('invoices')->insertGetId([
            'tenant_id' => $tenant, 'subscription_id' => $subscription, 'kind' => $kind, 'currency' => $currency,
            'total' => Money::format(array_sum(array_column($lines, 2))),
            'period_start' => $start, 'period_end' => $end, 'issued_at' => now(), 'due_at' => $due,
        ]);
        $this->db()->table('invoice_lines')->insert(array_map(
            fn (array $line): array => ['invoice_id' => $invoice, 'kind' => $line[0], 'description' => $line[1], 'amount' => Money::format($line[2])],
            $lines,
        ));

        return $invoice;
    }

    private function after(CarbonImmutable $start, string $cycle): CarbonImmutable
    {
        // shortcut: a period starting on the 31st ends on the 28th, and so do the next ones; anchor to the first start if it matters.
        return $cycle === 'yearly' ? $start->addYearsNoOverflow(1) : $start->addMonthsNoOverflow(1);
    }

    private function price(string $plan, string $cycle, string $currency): string
    {
        $price = $this->db()->table('plan_prices')->where(['plan_id' => $plan, 'cycle' => $cycle, 'currency' => $currency])->value('amount');

        return $price !== null ? (string) $price : throw new BillingException('no_price');
    }

    private function planName(string $plan): string
    {
        return (string) $this->db()->table('plans')->where('id', $plan)->value('name');
    }

    private function subscription(string $tenant): \stdClass
    {
        $sub = $this->db()->table('subscriptions')->where('tenant_id', $tenant)->whereNull('ended_at')->lockForUpdate()->first();

        return $sub ?? throw new BillingException('no_subscription');
    }
}
