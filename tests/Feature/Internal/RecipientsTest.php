<?php

namespace Tests\Feature\Internal;

use Firebase\JWT\JWT;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\CompanyTestCase;

class RecipientsTest extends CompanyTestCase
{
    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $pair = sodium_crypto_sign_keypair();
        $this->key = base64_encode(sodium_crypto_sign_secretkey($pair));
        config(['services.internal.notification.public_key' => base64_encode(sodium_crypto_sign_publickey($pair))]);
    }

    public function test_only_a_fresh_token_of_the_service_gets_in(): void
    {
        $now = now()->getTimestamp();
        $good = ['iss' => 'notification', 'aud' => 'core-api', 'tid' => $this->acme, 'iat' => $now, 'exp' => $now + 60];
        $other = base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));

        $this->ask($this->token($good))->assertOk();
        foreach ([
            null,
            'nonsense',
            JWT::encode($good, $other, 'EdDSA'),
            $this->token([...$good, 'iss' => 'payroll']),
            $this->token([...$good, 'aud' => 'company']),
            $this->token([...$good, 'exp' => $now - 1]),
            $this->token([...$good, 'exp' => $now + 3600]),
            $this->token(array_diff_key($good, ['exp' => null])),
        ] as $token) {
            $this->ask($token)->assertUnauthorized();
        }

        $this->ask($this->token([...$good, 'tid' => '0190a000-0000-7000-8000-000000000000']))->assertStatus(410);

        // Without the key no service gets in.
        config(['services.internal.notification.public_key' => null]);
        $this->ask($this->token($good))->assertUnauthorized();
    }

    public function test_people_of_the_company_in_the_token_who_are_still_members(): void
    {
        $here = $this->member('employee');
        $gone = $this->member('employee');
        DB::table('memberships')->where('login_email', $gone['email'])->update(['status' => 'suspended']);
        $request = $this->in(fn () => DB::table('core.approval_requests')->insertGetId([
            'type' => 'leave', 'title' => 'Two days', 'requested_by' => $here['user'], 'pipeline_version' => 1, 'steps' => '[]',
        ]));
        $now = now()->getTimestamp();
        $token = $this->token(['iss' => 'notification', 'aud' => 'core-api', 'tid' => $this->acme, 'iat' => $now, 'exp' => $now + 60]);

        $this->ask($token, [$here['user'], $gone['user']], (string) $request)->assertOk()
            ->assertJsonPath('company.name', 'acme')->assertJsonPath('request.title', 'Two days')->assertJsonPath('request.status', 'pending')
            ->assertJsonPath('database', DB::table('tenants')->where('id', $this->acme)->value('database_name'))
            ->assertJsonCount(1, 'users')->assertJsonPath('users.0.id', $here['user'])->assertJsonPath('users.0.email', $here['email']);
    }

    /** @param  array<string, mixed>  $claims */
    private function token(array $claims): string
    {
        return JWT::encode($claims, $this->key, 'EdDSA');
    }

    /**
     * @param  list<string>  $users
     * @return TestResponse<Response>
     */
    private function ask(?string $token, array $users = ['0190a000-0000-7000-8000-000000000001'], ?string $request = null): TestResponse
    {
        return $this->postJson('/internal/v1/recipients', ['user_ids' => $users, 'request_id' => $request],
            $token === null ? [] : ['Authorization' => "Bearer {$token}"]);
    }
}
