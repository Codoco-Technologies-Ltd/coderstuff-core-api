<?php

namespace Tests\Feature\Identity;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

class SignInTest extends IdentityTestCase
{
    /** @return array<string, array{string}> */
    public static function identifiers(): array
    {
        return [
            'email' => ['RINA@x.test'], 'phone, local' => ['01712345678'], 'phone, international' => ['+8801712345678'],
            'phone, with spaces' => ['01712-345 678'], 'employee ID' => ['emp-7'],
        ];
    }

    #[DataProvider('identifiers')]
    public function test_a_member_signs_in_with_any_identifier(string $identifier): void
    {
        $account = $this->person($this->acme, membership: ['login_phone' => '+8801712345678', 'employee_code' => 'EMP-7']);

        $access = $this->signIn($identifier)['access'];

        $this->as($access, 'GET', '/me')->assertOk()
            ->assertJsonPath('account.id', $account)->assertJsonPath('company.name', 'Acme');
    }

    public function test_every_refusal_looks_the_same(): void
    {
        $this->person($this->acme);
        $this->person($this->acme, ['email' => 'invited@x.test'], ['status' => 'invited']);
        $this->person($this->acme, ['email' => 'out@x.test'], ['status' => 'suspended']);
        $this->person($this->acme, ['email' => 'nopass@x.test', 'password_hash' => null]);
        $this->person($this->other, ['email' => 'elsewhere@x.test']);

        $refusals = [
            $this->login(extra: ['password' => 'wrong']),
            ...array_map(fn (string $who) => $this->login($who), ['nobody@x.test', 'invited@x.test', 'out@x.test', 'nopass@x.test', 'elsewhere@x.test']),
        ];

        foreach ($refusals as $refusal) {
            $refusal->assertStatus(422);
        }
        $this->assertCount(1, array_unique(array_map(fn ($r) => (string) $r->getContent(), $refusals)));
    }

    public function test_guessing_is_stopped_even_for_the_right_password(): void
    {
        $this->person($this->acme);
        for ($i = 0; $i < 5; $i++) {
            $this->login(extra: ['password' => 'wrong'])->assertStatus(422);
        }

        $wait = (int) $this->login()->assertStatus(429)->headers->get('Retry-After');
        $this->assertTrue($wait > 800 && $wait <= 900);
        // The same identifier at another company is counted separately.
        $this->person($this->other, ['email' => 'rina@x.test', 'email_verified_at' => null]);
        $this->login(company: 'other')->assertOk();
    }

    public function test_a_token_works_only_at_its_own_company(): void
    {
        $account = $this->person($this->acme);
        DB::table('memberships')->insert(['tenant_id' => $this->other, 'account_id' => $account, 'login_email' => 'rina@x.test', 'status' => 'active']);
        $tokens = $this->signIn();

        $this->as($tokens['access'], 'GET', '/me', company: 'other')->assertUnauthorized();
        $this->refresh($tokens['refresh'], 'other')->assertUnauthorized();
        // Trying it elsewhere must not damage the session.
        $this->refresh($tokens['refresh'])->assertOk();
    }

    public function test_an_expired_or_altered_token_is_refused(): void
    {
        $this->person($this->acme);
        $access = $this->signIn()['access'];
        [$head, $claims, $signature] = explode('.', $access);
        $unsigned = rtrim(strtr(base64_encode((string) json_encode(['alg' => 'none', 'typ' => 'JWT'])), '+/', '-_'), '=').".{$claims}.";

        $this->as($unsigned, 'GET', '/me')->assertUnauthorized();
        $this->as("{$head}.{$claims}.".strrev($signature), 'GET', '/me')->assertUnauthorized();
        $this->as('rubbish', 'GET', '/me')->assertUnauthorized();
        $this->as($access, 'GET', '/me')->assertOk();

        $this->travel(16)->minutes();
        $this->as($access, 'GET', '/me')->assertUnauthorized();
    }

    public function test_refresh_replaces_the_token_and_reuse_ends_the_session(): void
    {
        $this->person($this->acme);
        $first = $this->signIn();

        $second = $this->refresh($first['refresh'])->assertOk();
        $this->assertNotSame($first['refresh'], $second->json('refresh_token'));

        $this->refresh($first['refresh'])->assertUnauthorized();
        $this->refresh($second->json('refresh_token'))->assertUnauthorized();
        $this->as($second->json('access_token'), 'GET', '/me')->assertUnauthorized();
        $this->assertTrue(DB::table('audit_log')->where('action', 'session.reuse_detected')->exists());
    }

    public function test_a_browser_gets_the_refresh_token_only_in_a_locked_down_cookie(): void
    {
        $this->person($this->acme);

        $response = $this->login(extra: ['client' => 'web'])->assertOk()->assertJsonMissingPath('refresh_token');
        $cookie = $response->getCookie('refresh_token', false);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertTrue($cookie->isSecure());
        $this->assertSame('strict', $cookie->getSameSite());
        $this->assertNull($cookie->getDomain());

        $send = fn (string $origin) => $this->withCredentials()->withUnencryptedCookie('refresh_token', (string) $cookie->getValue())
            ->postJson($this->url('/auth/refresh'), [], ['Origin' => $origin]);
        $send('https://evil.example.test')->assertForbidden();
        // What came in as a cookie is never handed back in the body.
        $send('https://acme.example.test')->assertOk()->assertJsonMissingPath('refresh_token')->assertCookie('refresh_token');
    }

    public function test_another_companys_page_cannot_sign_a_browser_in(): void
    {
        $this->person($this->acme);
        $body = ['identifier' => 'rina@x.test', 'password' => self::PASSWORD];

        $this->postJson($this->url('/auth/login'), $body, ['Origin' => 'https://other.example.test'])->assertForbidden();
        $this->postJson($this->url('/auth/login'), $body, ['Origin' => 'null'])->assertForbidden();
        $this->postJson($this->url('/auth/login'), $body, ['Origin' => 'https://acme.example.test'])->assertOk();
    }

    public function test_signing_out_ends_access_at_once(): void
    {
        $this->person($this->acme);
        $tokens = $this->signIn();

        $this->as($tokens['access'], 'POST', '/auth/logout')->assertNoContent();

        $this->as($tokens['access'], 'GET', '/me')->assertUnauthorized();
        $this->refresh($tokens['refresh'])->assertUnauthorized();
    }

    public function test_suspension_ends_access_at_once(): void
    {
        $member = $this->person($this->acme);
        $this->person($this->acme, ['email' => 'boss@x.test'], ['is_owner' => true]);
        $staff = $this->signIn();
        $owner = $this->signIn('boss@x.test');

        DB::table('tenants')->where('id', $this->acme)->update(['state' => 'suspended']);
        $this->as($staff['access'], 'GET', '/me')->assertUnauthorized();
        $this->refresh($staff['refresh'])->assertUnauthorized();
        $this->login()->assertStatus(422);
        $this->as($owner['access'], 'GET', '/me')->assertOk();

        DB::table('tenants')->where('id', $this->acme)->update(['state' => 'active']);
        DB::table('memberships')->where('account_id', $member)->update(['status' => 'suspended']);
        $this->as($staff['access'], 'GET', '/me')->assertUnauthorized();
    }

    public function test_the_public_key_is_published(): void
    {
        $this->getJson('https://acme.example.test/.well-known/jwks.json')->assertOk()
            ->assertJsonPath('keys.0.kty', 'OKP')->assertJsonPath('keys.0.crv', 'Ed25519')->assertJsonMissingPath('keys.0.d');
    }

    public function test_without_a_token_the_answer_is_401_even_when_json_was_not_asked_for(): void
    {
        $this->get($this->url('/me'))->assertUnauthorized();
    }
}
