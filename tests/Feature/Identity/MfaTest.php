<?php

namespace Tests\Feature\Identity;

use Illuminate\Support\Facades\DB;

class MfaTest extends IdentityTestCase
{
    public function test_setting_up_needs_the_password(): void
    {
        $this->person($this->acme);
        $access = $this->signIn()['access'];

        $this->as($access, 'POST', '/me/mfa', ['password' => 'wrong'])->assertStatus(422);
        $this->assertSame(0, DB::table('mfa_factors')->count());

        $secret = $this->enrol($access)['secret'];
        $this->assertStringNotContainsString($secret, (string) DB::table('mfa_factors')->value('secret'));
    }

    public function test_sign_in_then_asks_for_a_code_that_works_once(): void
    {
        $this->person($this->acme);
        ['secret' => $secret] = $this->enrol($this->signIn()['access']);

        $challenge = fn (): string => $this->login()->assertOk()->assertJsonMissingPath('access_token')
            ->assertJsonPath('mfa_required', true)->json('challenge');
        $answer = fn (string $ticket, string $code) => $this->postJson($this->url('/auth/mfa'), ['challenge' => $ticket, 'code' => $code, 'client' => 'mobile']);

        $ticket = $challenge();
        $answer($ticket, '000000')->assertStatus(422);
        $code = $this->code($secret);
        $answer($ticket, $code)->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
        $answer($ticket, $code)->assertStatus(422);
        $answer($challenge(), $code)->assertStatus(422);
    }

    public function test_a_recovery_code_works_once(): void
    {
        $this->person($this->acme);
        ['recovery' => $recovery] = $this->enrol($this->signIn()['access']);
        $this->assertCount(10, $recovery);

        $use = fn () => $this->postJson($this->url('/auth/mfa'), ['challenge' => $this->login()->json('challenge'), 'code' => $recovery[0], 'client' => 'mobile']);
        $use()->assertOk();
        $use()->assertStatus(422);
    }

    public function test_codes_cannot_be_guessed(): void
    {
        $this->person($this->acme);
        ['secret' => $secret] = $this->enrol($this->signIn()['access']);
        $answer = fn (string $ticket, string $code) => $this->postJson($this->url('/auth/mfa'), ['challenge' => $ticket, 'code' => $code]);

        $ticket = $this->login()->json('challenge');
        for ($i = 0; $i < 5; $i++) {
            $answer($ticket, '000000')->assertStatus(422);
        }
        // Neither that challenge nor a new one gives the same person more guesses.
        $answer($ticket, $this->code($secret))->assertStatus(429);
        $answer($this->login()->json('challenge'), $this->code($secret))->assertStatus(429);
    }

    public function test_one_persons_wrong_passwords_do_not_block_another(): void
    {
        $this->person($this->acme);
        $this->person($this->acme, ['email' => 'karim@x.test']);
        $mine = $this->signIn()['access'];
        for ($i = 0; $i < 10; $i++) {
            $this->as($mine, 'POST', '/me/mfa', ['password' => 'wrong'])->assertStatus(422);
        }
        $this->as($mine, 'POST', '/me/mfa', ['password' => self::PASSWORD])->assertStatus(429);

        $this->as($this->signIn('karim@x.test')['access'], 'POST', '/me/mfa', ['password' => self::PASSWORD])->assertOk();
    }

    public function test_another_company_gives_no_extra_guesses(): void
    {
        $account = $this->person($this->acme, membership: ['employee_code' => 'E-7']);
        DB::table('memberships')->insert(['tenant_id' => $this->other, 'account_id' => $account, 'login_email' => 'rina@x.test', 'status' => 'active']);
        $secret = $this->enrol($this->signIn()['access'])['secret'];
        $answer = fn (string $company, string $code) => $this->postJson($this->url('/auth/mfa', $company), [
            'challenge' => $this->login(company: $company)->json('challenge'), 'code' => $code,
        ]);

        for ($i = 0; $i < 5; $i++) {
            $answer('acme', '000000')->assertStatus(422);
        }
        $answer('other', $this->code($secret))->assertStatus(429);
    }

    public function test_password_guesses_are_counted_per_person_across_companies(): void
    {
        $account = $this->person($this->acme, membership: ['employee_code' => 'E-7']);
        DB::table('memberships')->insert(['tenant_id' => $this->other, 'account_id' => $account, 'login_email' => 'rina@x.test', 'status' => 'active']);

        foreach (['acme', 'other'] as $company) {
            for ($i = 0; $i < 5; $i++) {
                $this->login(extra: ['password' => 'wrong'], company: $company)->assertStatus(422);
            }
        }
        // A third way to name the same person. Refused like a wrong password, so it says nothing about who exists.
        $this->login('E-7')->assertStatus(422)->assertJsonPath('code', 'invalid_credentials');

        // Whoever did the guessing cannot lock the person out from their own address.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $this->login('E-7')->assertOk();
    }

    public function test_an_owner_must_set_it_up_before_anything_else(): void
    {
        $this->person($this->acme, membership: ['is_owner' => true]);
        $access = $this->login()->assertOk()->assertJsonPath('mfa_setup_required', true)->json('access_token');

        $this->as($access, 'GET', '/me')->assertOk();
        $this->as($access, 'GET', '/me/sessions')->assertForbidden()->assertJsonPath('code', 'mfa_setup_required');

        $this->enrol($access);
        $this->as($access, 'GET', '/me/sessions')->assertOk();
    }

    public function test_turning_it_off_needs_the_password(): void
    {
        $this->person($this->acme);
        $access = $this->signIn()['access'];
        $this->enrol($access);

        $this->as($access, 'POST', '/me/mfa', ['password' => self::PASSWORD])->assertStatus(409);
        $this->as($access, 'DELETE', '/me/mfa', ['password' => 'wrong'])->assertStatus(422);
        $this->as($access, 'DELETE', '/me/mfa', ['password' => self::PASSWORD])->assertNoContent();
        $this->login()->assertJsonStructure(['access_token']);
    }
}
