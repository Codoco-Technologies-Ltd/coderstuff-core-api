<?php

namespace App\Modules\Core\Billing\Payments;

use App\Modules\Core\Billing\Billing;
use App\Modules\Core\Billing\BillingException;
use App\Modules\Core\Billing\Money;
use Illuminate\Database\Connection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Turns a gateway's word into a paid invoice, once. A callback only says which payment it is about; the gateway is asked
 * what happened, and what it answers is compared with what we asked for. A replay finds the payment decided and changes nothing.
 */
class Payments
{
    public function __construct(private readonly Billing $billing) {}

    public function gateway(string $name): Gateway
    {
        $class = config("billing.gateways.{$name}");
        $gateway = is_string($class) ? app($class) : null;

        return $gateway instanceof Gateway && $gateway->configured() ? $gateway : throw new BillingException('no_gateway');
    }

    /** Opens a payment for a company's own open invoice and says where to send the payer. */
    public function start(string $tenant, string $invoice, string $name, string $email): string
    {
        $gateway = $this->gateway($name);
        $found = $this->db()->table('invoices')->where('id', $invoice)->where('tenant_id', $tenant)->first(['status', 'total', 'currency']);

        if ($found === null) {
            throw new BillingException('no_invoice');
        }

        if ($found->status !== 'open' || Money::minor($found->total) <= 0) {
            throw new BillingException('not_open');
        }

        $id = (string) $this->db()->table('payments')->insertGetId([
            'invoice_id' => $invoice, 'gateway' => $name, 'amount' => $found->total, 'currency' => $found->currency,
        ]);

        try {
            $started = $gateway->start(
                $id, $found->total, $found->currency, route('payments.return', $name), route('payments.webhook', $name),
                (string) $this->db()->table('tenants')->where('id', $tenant)->value('name'), $email,
            );
        } catch (GatewayUnavailable $e) {
            $this->db()->table('payments')->where('id', $id)->update(['status' => 'failed']);

            throw $e;
        }

        $this->db()->table('payments')->where('id', $id)->update(['gateway_ref' => $started->ref]);

        return $started->url;
    }

    /**
     * The payment a callback is about, with its company.
     *
     * @param  array<string, mixed>  $callback
     */
    public function find(string $name, array $callback): stdClass
    {
        [$column, $value] = $this->gateway($name)->lookup($callback);

        $payment = $value === null ? null : $this->db()->table('payments')->join('invoices', 'invoices.id', '=', 'payments.invoice_id')
            ->where('payments.gateway', $name)->where("payments.{$column}", $value)->first(['payments.*', 'invoices.tenant_id']);

        return $payment ?? throw new BillingException('no_payment');
    }

    /**
     * @param  array<string, mixed>  $callback
     * @return string applied, unapplied or failed. Unapplied: the money came but the invoice was already paid or void, so it is owed back
     *
     * @throws GatewayUnavailable nothing is decided; the callback comes again
     */
    public function confirm(stdClass $payment, array $callback): string
    {
        if (in_array($payment->status, ['applied', 'unapplied'], true)) {
            return $payment->status;
        }

        try {
            $verified = $this->gateway($payment->gateway)->verify($payment, $callback);
        } catch (Declined) {
            return $this->fail($payment->id);
        }

        try {
            return $this->db()->transaction(function () use ($payment, $verified): string {
                $now = $this->db()->table('payments')->where('id', $payment->id)->lockForUpdate()->sole();

                // The other of two callbacks arriving together.
                if (in_array($now->status, ['applied', 'unapplied'], true)) {
                    return $now->status;
                }

                try {
                    $applied = $this->billing->recordPayment($now->invoice_id);
                } catch (BillingException $e) {
                    $applied = $e->getMessage() === 'void' ? false : throw $e;
                }

                $status = $applied ? 'applied' : 'unapplied';
                $this->db()->table('payments')->where('id', $now->id)->update(['status' => $status, 'receipt' => $verified->receipt, 'paid_at' => now()]);

                return $status;
            });
        } catch (UniqueConstraintViolationException) {
            // The gateway's transaction already paid another payment.
            return $this->fail($payment->id);
        }
    }

    /** Where the payer goes back to: their company's own address. */
    public function companyUrl(string $tenant): ?string
    {
        $host = $this->db()->table('domains')->where('tenant_id', $tenant)->whereNotNull('verified_at')->orderByDesc('is_primary')->value('host');

        return is_string($host) ? str_replace('{host}', $host, (string) config('identity.link_base')) : null;
    }

    private function fail(string $id): string
    {
        $this->db()->table('payments')->where('id', $id)->where('status', 'initiated')->update(['status' => 'failed']);

        return 'failed';
    }

    private function db(): Connection
    {
        return DB::connection('pgsql');
    }
}
