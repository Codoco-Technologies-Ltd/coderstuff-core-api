<?php

namespace App\Modules\Core\Billing\Http;

use App\Modules\Core\Billing\BillingException;
use App\Modules\Core\Billing\Payments\GatewayUnavailable;
use App\Modules\Core\Billing\Payments\Payments;
use App\Modules\Core\Identity\Http\Problem;
use App\Modules\Core\Identity\SignedIn;
use App\Modules\Core\Tenancy\Tenancy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The company's owner starts paying an open invoice. Outside the read-only group: a suspended company must be able to pay. */
class PaymentController
{
    public function __construct(private readonly Payments $payments, private readonly Tenancy $tenancy) {}

    public function store(Request $request, string $invoice): JsonResponse
    {
        $user = SignedIn::current();

        if (! $user->isOwner) {
            return Problem::response(403, 'forbidden', 'forbidden');
        }

        $data = $request->validate(['gateway' => ['required', 'string', 'in:'.implode(',', array_keys((array) config('billing.gateways')))]]);
        $email = (string) DB::connection('pgsql')->table('accounts')->where('id', $user->accountId)->value('email');

        try {
            return new JsonResponse(['url' => $this->payments->start((string) $this->tenancy->id(), $invoice, $data['gateway'], $email)], 201);
        } catch (BillingException $e) {
            return match ($e->getMessage()) {
                'no_invoice' => Problem::response(404, 'no_invoice', 'no_invoice'),
                'no_gateway' => Problem::response(422, 'no_gateway', 'no_gateway', 'gateway'),
                default => Problem::response(409, 'not_payable', 'not_payable'),
            };
        } catch (GatewayUnavailable $e) {
            report($e);

            return Problem::response(502, 'gateway_unavailable', 'gateway_unavailable');
        }
    }
}
