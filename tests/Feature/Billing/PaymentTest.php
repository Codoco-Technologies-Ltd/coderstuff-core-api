<?php

namespace Tests\Feature\Billing;

use App\Modules\Core\Billing\Billing;
use App\Modules\Core\Billing\Payments\GatewayUnavailable;
use App\Modules\Core\Billing\Payments\SslCommerz;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\CompanyTestCase;

class PaymentTest extends CompanyTestCase
{
    private const SSL = 'https://sandbox.sslcommerz.com';

    private const BKASH = 'https://tokenized.sandbox.bka.sh/v1.2.0-beta/tokenized/checkout';

    private string $invoice;

    private ?string $token = null;

    private int $bkash = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.sslcommerz.store_id' => 'teststore', 'services.sslcommerz.store_password' => 'testpass',
            'services.bkash.app_key' => 'key', 'services.bkash.app_secret' => 'secret', 'services.bkash.username' => 'user', 'services.bkash.password' => 'pass',
            'identity.link_base' => 'https://{host}',
        ]);
        Cache::forget('billing.bkash.token');
        DB::table('domains')->where('tenant_id', $this->acme)->update(['verified_at' => now()]);
        $plan = (string) DB::table('plans')->where('code', 'standard')->value('id');
        DB::table('plan_prices')->insert(['plan_id' => $plan, 'cycle' => 'monthly', 'currency' => 'BDT', 'amount' => '1000.00']);
        DB::table('tenants')->where('id', $this->acme)->update(['state' => 'trial', 'trial_ends_at' => now()->addDays(10)]);
        $this->invoice = app(Billing::class)->subscribe($this->acme, $plan, 'monthly');
    }

    /** @return TestResponse<Response> */
    private function pay(string $gateway, ?string $invoice = null, ?string $token = null): TestResponse
    {
        return $this->as($token ?? $this->token ??= $this->owner()['token'], 'POST', '/billing/invoices/'.($invoice ?? $this->invoice).'/pay', ['gateway' => $gateway]);
    }

    private function state(): string
    {
        return (string) DB::table('tenants')->where('id', $this->acme)->value('state');
    }

    private function paymentId(): string
    {
        return (string) DB::table('payments')->orderByDesc('created_at')->value('id');
    }

    /**
     * Replaces what is faked: a stub added later never wins over an earlier one.
     *
     * @param  array<string, mixed>  $stubs
     */
    private function fake(array $stubs): void
    {
        Http::swap(new Factory);
        Http::fake($stubs);
    }

    private function sslStart(): void
    {
        $this->fake([self::SSL.'/gwprocess/*' => fn () => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://sandbox.sslcommerz.com/pay/abc', 'sessionkey' => Str::random(20)])]);
    }

    /** @param array<string, mixed> $over */
    private function sslValid(string $tran, array $over = []): void
    {
        $this->fake([self::SSL.'/validator/*' => Http::response([
            'status' => 'VALID', 'tran_id' => $tran, 'val_id' => 'VAL1', 'amount' => '1000.00', 'currency_type' => 'BDT', 'risk_level' => '0',
            ...$over,
        ])]);
    }

    private function bkashStart(): void
    {
        $this->fake([
            self::BKASH.'/token/grant' => Http::response(['id_token' => 'TOKEN', 'statusCode' => '0000']),
            self::BKASH.'/create' => fn () => Http::response(['statusCode' => '0000', 'paymentID' => 'BK'.++$this->bkash, 'bkashURL' => 'https://sandbox.bka.sh/pay/BK1']),
        ]);
    }

    public function test_starting_a_payment_opens_it_and_sends_our_reference_and_the_exact_amount(): void
    {
        $this->sslStart();
        $response = $this->pay('sslcommerz')->assertStatus(201);

        $this->assertSame('https://sandbox.sslcommerz.com/pay/abc', $response->json('url'));
        $row = DB::table('payments')->sole();
        $this->assertSame(['initiated', '1000.00', 'BDT', 20], [$row->status, $row->amount, $row->currency, strlen((string) $row->gateway_ref)]);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'gwprocess') && $r['tran_id'] === $row->id && $r['total_amount'] === '1000.00'
            && $r['currency'] === 'BDT' && str_ends_with($r['ipn_url'], '/webhooks/payments/sslcommerz'));
    }

    public function test_only_the_owner_pays_only_their_own_open_invoice_with_a_working_gateway(): void
    {
        $this->sslStart();
        $member = $this->account('member@acme.test', $this->acme);
        $this->assertTrue($member !== '');
        $this->pay('sslcommerz', null, $this->signIn('member@acme.test'))->assertForbidden();

        $other = $this->company('other');
        DB::table('tenants')->where('id', $other)->update(['state' => 'trial']);
        $foreign = app(Billing::class)->subscribe($other, (string) DB::table('plans')->where('code', 'standard')->value('id'), 'monthly');
        $this->pay('sslcommerz', $foreign)->assertNotFound();

        $this->pay('nagad')->assertStatus(422);
        config(['services.bkash.app_key' => '']);
        $this->pay('bkash')->assertStatus(422)->assertJsonPath('code', 'no_gateway');

        $this->assertSame(0, DB::table('payments')->count());
        DB::table('invoices')->where('id', $this->invoice)->update(['status' => 'paid', 'paid_at' => now()]);
        $this->pay('sslcommerz')->assertStatus(409)->assertJsonPath('code', 'not_payable');
    }

    public function test_a_gateway_that_is_down_leaves_a_failed_payment_and_the_invoice_open(): void
    {
        $this->fake([self::SSL.'/gwprocess/*' => Http::response(['status' => 'FAILED', 'failedreason' => 'Invalid Information'])]);
        $this->pay('sslcommerz')->assertStatus(502)->assertJsonPath('code', 'gateway_unavailable');

        $this->assertSame('failed', DB::table('payments')->value('status'));
        $this->assertSame('open', DB::table('invoices')->where('id', $this->invoice)->value('status'));
    }

    public function test_sslcommerz_ipn_pays_the_invoice_once_and_a_replay_changes_nothing(): void
    {
        $this->sslStart();
        $this->pay('sslcommerz')->assertStatus(201);
        $id = $this->paymentId();
        $this->sslValid($id);

        $body = ['tran_id' => $id, 'val_id' => 'VAL1', 'status' => 'VALID'];
        $this->postJson('/webhooks/payments/sslcommerz', $body)->assertOk()->assertJsonPath('status', 'applied');
        $paidAt = DB::table('invoices')->where('id', $this->invoice)->value('paid_at');

        $this->travel(1)->hours();
        $this->postJson('/webhooks/payments/sslcommerz', $body)->assertOk()->assertJsonPath('status', 'applied');
        $this->postJson('/webhooks/payments/sslcommerz', $body)->assertOk();

        $this->assertSame($paidAt, DB::table('invoices')->where('id', $this->invoice)->value('paid_at'));
        $this->assertSame(['applied', 'VAL1'], [DB::table('payments')->value('status'), DB::table('payments')->value('receipt')]);
        $this->assertSame('active', $this->state());
        $this->assertSame(1, DB::table('tenant_state_changes')->where('tenant_id', $this->acme)->where('to_state', 'active')->count());
        // The gateway was asked once; the replays were answered from our own record.
        $this->assertSame(1, Http::recorded(fn (Request $r) => str_contains($r->url(), 'validationserverAPI'))->count());
    }

    public function test_the_payer_returns_to_their_company_and_a_suspended_company_can_pay_its_way_out(): void
    {
        DB::table('tenants')->where('id', $this->acme)->update(['state' => 'suspended']);
        $this->sslStart();
        $token = $this->owner()['token'];
        $this->pay('sslcommerz', null, $token)->assertStatus(201);
        $id = $this->paymentId();
        $this->sslValid($id);

        $this->post('/payments/sslcommerz/return', ['tran_id' => $id, 'val_id' => 'VAL1', 'status' => 'VALID'])
            ->assertRedirect('https://acme.example.test/billing?payment=applied')->assertStatus(303);
        $this->assertSame('active', $this->state());
    }

    public function test_nothing_in_the_callback_is_believed(): void
    {
        $this->sslStart();
        $this->pay('sslcommerz')->assertStatus(201);
        $id = $this->paymentId();
        $body = ['tran_id' => $id, 'val_id' => 'VAL1', 'status' => 'VALID', 'amount' => '1000.00'];

        // A valid transaction of another payment, or of a smaller amount, or in another currency, or one held for risk.
        foreach ([['tran_id' => '0198f0f0-0000-7000-8000-000000000000'], ['amount' => '10.00'], ['currency_type' => 'USD'], ['risk_level' => '1'], ['status' => 'INVALID_TRANSACTION']] as $over) {
            $this->sslValid($id, $over);
            $this->postJson('/webhooks/payments/sslcommerz', $body)->assertOk()->assertJsonPath('status', 'failed');
            $this->assertSame('open', DB::table('invoices')->where('id', $this->invoice)->value('status'));
        }

        // The payer backing out sends no val_id, and the gateway is not even asked.
        $this->fake([]);
        $this->postJson('/webhooks/payments/sslcommerz', ['tran_id' => $id, 'status' => 'CANCELLED'])->assertOk()->assertJsonPath('status', 'failed');
        Http::assertNothingSent();

        // Unknown payments and made-up gateways are not found.
        $this->postJson('/webhooks/payments/sslcommerz', ['tran_id' => 'not-a-uuid'])->assertNotFound();
        $this->postJson('/webhooks/payments/sslcommerz', ['tran_id' => '0198f0f0-0000-7000-8000-000000000000'])->assertNotFound();
        $this->postJson('/webhooks/payments/nagad', $body)->assertNotFound();

        // A held payment released later is still paid.
        $this->sslValid($id);
        $this->postJson('/webhooks/payments/sslcommerz', $body)->assertOk()->assertJsonPath('status', 'applied');
        $this->assertSame('paid', DB::table('invoices')->where('id', $this->invoice)->value('status'));
    }

    public function test_when_the_gateway_cannot_be_asked_nothing_is_decided_and_the_retry_succeeds(): void
    {
        $this->sslStart();
        $this->pay('sslcommerz')->assertStatus(201);
        $id = $this->paymentId();
        $body = ['tran_id' => $id, 'val_id' => 'VAL1'];

        $this->fake([self::SSL.'/validator/*' => Http::response('', 503)]);
        $this->postJson('/webhooks/payments/sslcommerz', $body)->assertStatus(503);
        $this->assertSame('initiated', DB::table('payments')->value('status'));

        $this->sslValid($id);
        $this->postJson('/webhooks/payments/sslcommerz', $body)->assertOk()->assertJsonPath('status', 'applied');
    }

    public function test_bkash_executes_the_payment_when_the_payer_returns_and_asks_again_on_a_replay(): void
    {
        $this->bkashStart();
        $this->pay('bkash')->assertStatus(201)->assertJsonPath('url', 'https://sandbox.bka.sh/pay/BK1');
        $id = $this->paymentId();
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/create') && $r['merchantInvoiceNumber'] === $id && $r['amount'] === '1000.00'
            && $r['mode'] === '0011' && $r->header('Authorization') === ['TOKEN'] && $r->header('X-APP-Key') === ['key']);

        $done = ['statusCode' => '0000', 'transactionStatus' => 'Completed', 'trxID' => 'TRX1', 'amount' => '1000', 'currency' => 'BDT', 'merchantInvoiceNumber' => $id, 'paymentID' => 'BK1'];
        $this->fake([self::BKASH.'/token/grant' => Http::response(['id_token' => 'TOKEN']), self::BKASH.'/execute' => Http::response($done)]);

        $this->get('/payments/bkash/return?paymentID=BK1&status=success')->assertRedirect('https://acme.example.test/billing?payment=applied');
        $this->get('/payments/bkash/return?paymentID=BK1&status=success')->assertRedirect('https://acme.example.test/billing?payment=applied');
        $this->assertSame(['applied', 'TRX1'], [DB::table('payments')->value('status'), DB::table('payments')->value('receipt')]);
        $this->assertSame('active', $this->state());
        $this->assertSame(1, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/execute'))->count());
    }

    public function test_bkash_falls_back_to_the_payments_state_when_it_was_executed_already(): void
    {
        $this->bkashStart();
        $this->pay('bkash')->assertStatus(201);
        $id = $this->paymentId();
        $done = ['transactionStatus' => 'Completed', 'trxID' => 'TRX1', 'amount' => '1000.00', 'currency' => 'BDT', 'merchantInvoiceNumber' => $id];
        $this->fake([
            self::BKASH.'/token/grant' => Http::response(['id_token' => 'TOKEN']),
            self::BKASH.'/execute' => Http::response(['statusCode' => '2062', 'statusMessage' => 'The payment has already been completed']),
            self::BKASH.'/payment/status' => Http::response($done),
        ]);

        $this->postJson('/webhooks/payments/bkash', ['paymentID' => 'BK1', 'status' => 'success'])->assertOk()->assertJsonPath('status', 'applied');
    }

    public function test_bkash_cancelled_failed_or_for_another_payment_is_not_paid(): void
    {
        $this->bkashStart();
        $this->pay('bkash')->assertStatus(201);
        $id = $this->paymentId();

        $this->fake([]);
        $this->postJson('/webhooks/payments/bkash', ['paymentID' => 'BK1', 'status' => 'cancel'])->assertOk()->assertJsonPath('status', 'failed');
        Http::assertNothingSent();

        foreach ([['merchantInvoiceNumber' => 'other'], ['amount' => '1'], ['currency' => 'USD'], ['transactionStatus' => 'Initiated']] as $over) {
            $this->fake([self::BKASH.'/token/grant' => Http::response(['id_token' => 'TOKEN']), '*' => Http::response([
                'statusCode' => '0000', 'transactionStatus' => 'Completed', 'trxID' => 'TRX1', 'amount' => '1000', 'currency' => 'BDT', 'merchantInvoiceNumber' => $id, ...$over,
            ])]);
            $this->postJson('/webhooks/payments/bkash', ['paymentID' => 'BK1', 'status' => 'success'])->assertOk()->assertJsonPath('status', 'failed');
        }

        $this->assertSame('open', DB::table('invoices')->where('id', $this->invoice)->value('status'));
        $this->postJson('/webhooks/payments/bkash', ['paymentID' => 'unknown', 'status' => 'success'])->assertNotFound();
    }

    public function test_a_second_payment_for_a_paid_or_void_invoice_is_kept_as_unapplied_so_it_can_be_refunded(): void
    {
        $this->sslStart();
        $token = $this->owner()['token'];
        $this->pay('sslcommerz', null, $token)->assertStatus(201);
        $first = $this->paymentId();
        $this->travel(1)->second();
        $this->pay('sslcommerz', null, $token)->assertStatus(201);
        $second = $this->paymentId();
        $this->assertNotSame($first, $second);

        $this->sslValid($first);
        $this->postJson('/webhooks/payments/sslcommerz', ['tran_id' => $first, 'val_id' => 'VAL1'])->assertJsonPath('status', 'applied');
        $this->sslValid($second, ['val_id' => 'VAL2']);
        $this->postJson('/webhooks/payments/sslcommerz', ['tran_id' => $second, 'val_id' => 'VAL2'])->assertJsonPath('status', 'unapplied');

        $this->assertSame(['applied', 'unapplied'], DB::table('payments')->orderBy('paid_at')->pluck('status')->all());
        $this->assertSame(1, DB::table('tenant_state_changes')->where('tenant_id', $this->acme)->where('to_state', 'active')->count());
    }

    public function test_a_gateway_transaction_cannot_pay_two_payments(): void
    {
        $this->sslStart();
        $token = $this->owner()['token'];
        $this->pay('sslcommerz', null, $token)->assertStatus(201);
        $first = $this->paymentId();
        $this->travel(1)->second();
        $this->pay('sslcommerz', null, $token)->assertStatus(201);
        $second = $this->paymentId();

        // The same val_id for both, which the gateway would never validate for two of our references; the database refuses anyway.
        $this->sslValid($first);
        $this->postJson('/webhooks/payments/sslcommerz', ['tran_id' => $first, 'val_id' => 'VAL1'])->assertJsonPath('status', 'applied');
        $this->sslValid($second);
        $this->postJson('/webhooks/payments/sslcommerz', ['tran_id' => $second, 'val_id' => 'VAL1'])->assertJsonPath('status', 'failed');
        $this->assertSame(['applied', 'failed'], DB::table('payments')->orderBy('created_at')->pluck('status')->all());
    }

    public function test_the_database_keeps_a_payment_honest(): void
    {
        $this->sslStart();
        $this->pay('sslcommerz')->assertStatus(201);
        $this->expectException(\PDOException::class);
        // Applied without a receipt.
        DB::table('payments')->update(['status' => 'applied', 'paid_at' => now()]);
    }

    public function test_a_failed_connection_does_not_carry_the_store_password_into_the_logs(): void
    {
        $this->fake([self::SSL.'/validator/*' => fn () => throw new ConnectionException('cURL error 28 for https://sandbox.sslcommerz.com/validator?store_passwd=testpass')]);
        $payment = (object) ['id' => 'x', 'amount' => '1.00', 'currency' => 'BDT', 'gateway_ref' => null];

        try {
            app(SslCommerz::class)->verify($payment, ['val_id' => 'VAL1']);
            $this->fail('The connection failure was not reported.');
        } catch (GatewayUnavailable $e) {
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString('testpass', (string) $e);
        }
    }
}
