<?php

namespace App\Modules\Core\Billing\Payments;

use App\Modules\Core\Billing\Money;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** bKash tokenized checkout. The payer returns with a paymentID; the money moves only when we execute it, so it is checked there. */
class Bkash implements Gateway
{
    public function configured(): bool
    {
        foreach (['app_key', 'app_secret', 'username', 'password'] as $key) {
            if (blank(config("services.bkash.{$key}"))) {
                return false;
            }
        }

        return true;
    }

    public function start(string $payment, string $amount, string $currency, string $returnUrl, string $notifyUrl, string $company, string $email): Started
    {
        $answer = $this->call('/create', [
            'mode' => '0011', 'payerReference' => $payment, 'callbackURL' => $returnUrl,
            'amount' => $amount, 'currency' => $currency, 'intent' => 'sale', 'merchantInvoiceNumber' => $payment,
        ]);

        if (($answer['statusCode'] ?? null) !== '0000' || ! is_string($answer['bkashURL'] ?? null) || ! is_string($answer['paymentID'] ?? null)) {
            throw new GatewayUnavailable('bKash refused the payment: '.($answer['statusMessage'] ?? 'no reason given'));
        }

        return new Started($answer['bkashURL'], $answer['paymentID']);
    }

    /** @param array<string, mixed> $callback */
    public function lookup(array $callback): array
    {
        $id = $callback['paymentID'] ?? null;

        return ['gateway_ref', is_string($id) && Str::length($id) <= 100 ? $id : null];
    }

    /** @param array<string, mixed> $callback */
    public function verify(\stdClass $payment, array $callback): Verified
    {
        if (($callback['status'] ?? null) !== 'success') {
            throw new Declined('The payer did not complete the payment.');
        }

        $body = ['paymentID' => $payment->gateway_ref];
        $answer = $this->call('/execute', $body);

        // Executing twice fails, as when a callback is replayed: ask for the payment's state instead.
        if (($answer['transactionStatus'] ?? null) !== 'Completed') {
            $answer = $this->call('/payment/status', $body);
        }

        $paid = ($answer['transactionStatus'] ?? null) === 'Completed' && is_string($answer['trxID'] ?? null);
        $same = ($answer['merchantInvoiceNumber'] ?? null) === $payment->id
            && ($answer['currency'] ?? null) === $payment->currency
            && is_numeric($answer['amount'] ?? null) && Money::minor((string) $answer['amount']) === Money::minor($payment->amount);

        if (! $paid || ! $same) {
            throw new Declined('bKash does not confirm this payment.');
        }

        return new Verified($answer['trxID']);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function call(string $path, array $body): array
    {
        try {
            $response = $this->http($this->token())->post($this->base().$path, $body);
        } catch (ConnectionException) {
            // Not chained: its message carries the address, which for SSLCommerz includes the store password.
            throw new GatewayUnavailable('bKash could not be reached.');
        }

        $json = $response->json();

        if ($response->serverError() || ! is_array($json)) {
            throw new GatewayUnavailable('bKash gave no usable answer.');
        }

        return $json;
    }

    /** A token lasts an hour; one is kept for most of it. */
    private function token(): string
    {
        return Cache::remember('billing.bkash.token', 3000, function (): string {
            try {
                $response = Http::timeout(15)->withHeaders([
                    'username' => (string) config('services.bkash.username'), 'password' => (string) config('services.bkash.password'),
                ])->post($this->base().'/token/grant', [
                    'app_key' => config('services.bkash.app_key'), 'app_secret' => config('services.bkash.app_secret'),
                ]);
            } catch (ConnectionException) {
                throw new GatewayUnavailable('bKash could not be reached.');
            }

            $token = $response->json('id_token');

            return is_string($token) && $token !== '' ? $token : throw new GatewayUnavailable('bKash gave no token.');
        });
    }

    private function http(string $token): PendingRequest
    {
        return Http::timeout(15)->withHeaders(['Authorization' => $token, 'X-APP-Key' => (string) config('services.bkash.app_key')]);
    }

    private function base(): string
    {
        return rtrim((string) config('services.bkash.base'), '/');
    }
}
