<?php

namespace App\Modules\Core\Billing\Http;

use App\Modules\Core\Billing\BillingException;
use App\Modules\Core\Billing\Payments\GatewayUnavailable;
use App\Modules\Core\Billing\Payments\Payments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use stdClass;

/** What the gateways call: no company address, no token. Nothing in the request is believed; the gateway is asked. */
class PaymentCallbackController
{
    public function __construct(private readonly Payments $payments) {}

    /** The payer, back from the gateway's page: on to their company's billing screen. */
    public function back(Request $request, string $gateway): RedirectResponse|JsonResponse
    {
        $payment = $this->find($gateway, $request);

        try {
            $status = $this->payments->confirm($payment, $request->all());
        } catch (GatewayUnavailable $e) {
            report($e);
            $status = 'pending';
        }

        $base = $this->payments->companyUrl($payment->tenant_id);

        return $base === null ? new JsonResponse(['status' => $status]) : redirect()->away("{$base}/billing?payment={$status}", 303);
    }

    /** The gateway's own call. Anything but 200 makes it try again later. */
    public function notify(Request $request, string $gateway): JsonResponse
    {
        $payment = $this->find($gateway, $request);

        try {
            return new JsonResponse(['status' => $this->payments->confirm($payment, $request->all())]);
        } catch (GatewayUnavailable $e) {
            report($e);

            return new JsonResponse(['status' => 'pending'], 503);
        }
    }

    private function find(string $gateway, Request $request): stdClass
    {
        try {
            return $this->payments->find($gateway, $request->all());
        } catch (BillingException) {
            abort(404);
        }
    }
}
