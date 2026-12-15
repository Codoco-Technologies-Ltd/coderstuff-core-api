<?php

namespace App\Modules\Core\Billing\Payments;

use App\Modules\Core\Billing\Money;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** SSLCommerz v4 hosted checkout. The payer returns with a val_id, which is only ever a question to their validation API. */
class SslCommerz implements Gateway
{
    public function configured(): bool
    {
        return filled(config('services.sslcommerz.store_id')) && filled(config('services.sslcommerz.store_password'));
    }

    public function start(string $payment, string $amount, string $currency, string $returnUrl, string $notifyUrl, string $company, string $email): Started
    {
        // shortcut: the address fields are fixed, until a company has billing details (T037).
        $answer = $this->call(fn (PendingRequest $http) => $http->asForm()->post($this->base().'/gwprocess/v4/api.php', [
            'store_id' => config('services.sslcommerz.store_id'), 'store_passwd' => config('services.sslcommerz.store_password'),
            'total_amount' => $amount, 'currency' => $currency, 'tran_id' => $payment,
            'success_url' => $returnUrl, 'fail_url' => $returnUrl, 'cancel_url' => $returnUrl, 'ipn_url' => $notifyUrl,
            'cus_name' => $company, 'cus_email' => $email, 'cus_add1' => 'Dhaka', 'cus_city' => 'Dhaka', 'cus_country' => 'Bangladesh', 'cus_phone' => '01700000000',
            'shipping_method' => 'NO', 'product_name' => 'Subscription', 'product_category' => 'Service', 'product_profile' => 'general',
        ]));

        if (($answer['status'] ?? null) !== 'SUCCESS' || ! is_string($answer['GatewayPageURL'] ?? null) || ! is_string($answer['sessionkey'] ?? null)) {
            throw new GatewayUnavailable('SSLCommerz refused the payment: '.($answer['failedreason'] ?? 'no reason given'));
        }

        return new Started($answer['GatewayPageURL'], $answer['sessionkey']);
    }

    /** @param array<string, mixed> $callback */
    public function lookup(array $callback): array
    {
        $id = $callback['tran_id'] ?? null;

        return ['id', is_string($id) && Str::isUuid($id) ? $id : null];
    }

    /** @param array<string, mixed> $callback */
    public function verify(\stdClass $payment, array $callback): Verified
    {
        $valId = $callback['val_id'] ?? null;

        if (! is_string($valId) || $valId === '') {
            throw new Declined('The payer did not complete the payment.');
        }

        $answer = $this->call(fn (PendingRequest $http) => $http->get($this->base().'/validator/api/validationserverAPI.php', [
            'val_id' => $valId, 'store_id' => config('services.sslcommerz.store_id'), 'store_passwd' => config('services.sslcommerz.store_password'),
            'v' => 1, 'format' => 'json',
        ]));

        // risk_level 1: SSLCommerz is holding it for review. The IPN comes again once it is released.
        $paid = in_array($answer['status'] ?? null, ['VALID', 'VALIDATED'], true) && ($answer['risk_level'] ?? '0') === '0';
        $same = ($answer['tran_id'] ?? null) === $payment->id
            && ($answer['currency_type'] ?? null) === $payment->currency
            && is_numeric($answer['amount'] ?? null) && Money::minor((string) $answer['amount']) === Money::minor($payment->amount);

        if (! $paid || ! $same) {
            throw new Declined('SSLCommerz does not confirm this payment.');
        }

        return new Verified($valId);
    }

    private function base(): string
    {
        return rtrim((string) config('services.sslcommerz.base'), '/');
    }

    /** @return array<string, mixed> */
    private function call(callable $send): array
    {
        try {
            $response = $send(Http::timeout(15));
        } catch (ConnectionException) {
            // Not chained: its message carries the address, which for SSLCommerz includes the store password.
            throw new GatewayUnavailable('SSLCommerz could not be reached.');
        }

        $json = $response->json();

        if ($response->serverError() || ! is_array($json)) {
            throw new GatewayUnavailable('SSLCommerz gave no usable answer.');
        }

        return $json;
    }
}
