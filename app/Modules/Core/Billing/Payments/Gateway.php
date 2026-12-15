<?php

namespace App\Modules\Core\Billing\Payments;

/** One way to take money. A gateway only starts a payment and checks one; what a payment means for the company is Payments. */
interface Gateway
{
    /** False until its keys are set, so a company is never sent to a gateway that cannot work. */
    public function configured(): bool;

    /**
     * @param  string  $payment  our reference: the payment's id
     * @param  string  $amount  as "1000.00"
     *
     * @throws GatewayUnavailable
     */
    public function start(string $payment, string $amount, string $currency, string $returnUrl, string $notifyUrl, string $company, string $email): Started;

    /**
     * Which payment a callback is about, as a column and a value. Taken from the request, so only ever a key to look up with.
     *
     * @param  array<string, mixed>  $callback
     * @return array{0: string, 1: ?string}
     */
    public function lookup(array $callback): array;

    /**
     * Asks the gateway itself whether the money arrived. Nothing in the callback is believed.
     *
     * @param  array<string, mixed>  $callback
     *
     * @throws Declined the gateway says no, or says something other than what we asked for
     * @throws GatewayUnavailable it could not be asked
     */
    public function verify(\stdClass $payment, array $callback): Verified;
}
