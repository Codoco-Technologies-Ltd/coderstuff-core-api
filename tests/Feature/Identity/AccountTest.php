<?php

namespace Tests\Feature\Identity;

use App\Modules\Core\Identity\Http\Attempts;
use App\Modules\Core\Identity\Links;
use App\Modules\Core\Identity\Mail\InvitationMail;
use App\Modules\Core\Identity\Mail\ResetPasswordMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

class AccountTest extends IdentityTestCase
{
    private const NEW_PASSWORD = 'another-long-passphrase';

    public function test_forgetting_a_password_says_the_same_to_everyone(): void
    {
        $this->person($this->acme);
        $this->person($this->acme, ['email' => 'unproven@x.test', 'email_verified_at' => null]);

        foreach (['rina@x.test', 'unproven@x.test', 'nobody@x.test'] as $identifier) {
            $this->postJson($this->url('/auth/password/forgot'), ['identifier' => $identifier])->assertStatus(202)->assertExactJson([]);
        }

        Mail::assertSent(ResetPasswordMail::class, 1);
    }

    public function test_a_reset_link_works_once_and_signs_everyone_out(): void
    {
        $this->person($this->acme);
        $session = $this->signIn();
        $token = $this->resetToken();

        $reset = fn (string $company) => $this->postJson($this->url('/auth/password/reset', $company), ['token' => $token, 'password' => self::NEW_PASSWORD]);
        $reset('other')->assertStatus(422);
        $reset('acme')->assertNoContent();
        $reset('acme')->assertStatus(422);

        $this->as($session['access'], 'GET', '/me')->assertUnauthorized();
        $this->login()->assertStatus(422);
        $this->login(extra: ['password' => self::NEW_PASSWORD])->assertOk();
        $this->assertStringStartsWith('$argon2id$', (string) DB::table('accounts')->value('password_hash'));
    }

    public function test_an_old_reset_link_does_not_work(): void
    {
        $this->person($this->acme);
        $token = $this->resetToken();
        $this->travel(61)->minutes();

        $this->postJson($this->url('/auth/password/reset'), ['token' => $token, 'password' => self::NEW_PASSWORD])->assertStatus(422);
    }

    public function test_a_short_password_is_refused_and_the_link_survives(): void
    {
        $this->person($this->acme);
        $token = $this->resetToken();

        $this->postJson($this->url('/auth/password/reset'), ['token' => $token, 'password' => 'short'])->assertStatus(422);
        $this->postJson($this->url('/auth/password/reset'), ['token' => $token, 'password' => self::NEW_PASSWORD])->assertNoContent();
    }

    public function test_an_invited_person_chooses_a_password_and_is_verified(): void
    {
        $account = $this->person($this->acme, ['email_verified_at' => null, 'password_hash' => null], ['status' => 'invited']);
        app(Links::class)->invite($this->acme, $account);
        $token = $this->mailed(InvitationMail::class);
        $body = ['token' => $token, 'password' => self::NEW_PASSWORD];

        $this->postJson($this->url('/invitations/accept', 'other'), $body)->assertStatus(422);
        $this->postJson($this->url('/invitations/accept'), $body)->assertNoContent();
        $this->postJson($this->url('/invitations/accept'), $body)->assertStatus(422);

        $this->assertNotNull(DB::table('accounts')->where('id', $account)->value('email_verified_at'));
        $this->assertSame('active', DB::table('memberships')->value('status'));
        $this->login(extra: ['password' => self::NEW_PASSWORD])->assertOk();
    }

    public function test_an_invitation_cannot_change_the_password_of_an_existing_account(): void
    {
        $account = $this->person($this->acme, membership: ['status' => 'invited']);
        app(Links::class)->invite($this->acme, $account);
        $token = $this->mailed(InvitationMail::class);

        $this->postJson($this->url('/invitations/accept'), ['token' => $token, 'password' => self::NEW_PASSWORD])->assertStatus(422);
        $this->assertTrue(Hash::check(self::PASSWORD, (string) DB::table('accounts')->where('id', $account)->value('password_hash')));
        $this->postJson($this->url('/invitations/accept'), ['token' => $token, 'password' => self::PASSWORD])->assertNoContent();
    }

    public function test_forgetting_the_password_of_an_unaccepted_invitation_sends_a_new_one(): void
    {
        $this->person($this->acme, ['email_verified_at' => null, 'password_hash' => null], ['status' => 'invited']);

        $this->postJson($this->url('/auth/password/forgot'), ['identifier' => 'rina@x.test'])->assertStatus(202);

        Mail::assertSent(InvitationMail::class, 1);
    }

    public function test_an_invitation_cannot_be_used_to_guess_a_password_or_claim_an_address(): void
    {
        $account = $this->person($this->acme, ['email_verified_at' => null], ['status' => 'invited']);
        app(Links::class)->invite($this->acme, $account);
        $token = $this->mailed(InvitationMail::class);
        $accept = fn (string $password) => $this->postJson($this->url('/invitations/accept'), ['token' => $token, 'password' => $password]);

        for ($i = 0; $i < 5; $i++) {
            $accept('a-wrong-guess-'.$i)->assertStatus(422);
        }
        $accept(self::PASSWORD)->assertStatus(429);

        Attempts::clear("accept:{$account}");
        $accept(self::PASSWORD)->assertNoContent();
        // A company typed this address, so accepting with an existing password proves nothing about it.
        $this->assertNull(DB::table('accounts')->where('id', $account)->value('email_verified_at'));
    }

    public function test_reset_emails_cannot_be_used_to_flood_someone(): void
    {
        $this->person($this->acme);

        for ($i = 0; $i < 6; $i++) {
            $this->postJson($this->url('/auth/password/forgot'), ['identifier' => 'rina@x.test'])->assertStatus(202);
        }

        Mail::assertSent(ResetPasswordMail::class, 3);
    }

    public function test_session_times_are_iso_8601(): void
    {
        $this->person($this->acme);
        $access = $this->signIn()['access'];

        $session = $this->as($access, 'GET', '/me/sessions')->assertOk()->json('data.0');
        foreach (['created_at', 'last_seen_at'] as $field) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $session[$field]);
        }
    }

    public function test_another_company_cannot_use_up_a_persons_reset_emails(): void
    {
        $this->person($this->acme);
        for ($i = 0; $i < 3; $i++) {
            $this->postJson($this->url('/auth/password/forgot', 'other'), ['identifier' => 'rina@x.test'])->assertStatus(202);
        }

        $this->postJson($this->url('/auth/password/forgot'), ['identifier' => 'rina@x.test'])->assertStatus(202);

        Mail::assertSent(ResetPasswordMail::class, 1);
    }

    public function test_changing_the_password_ends_the_other_sessions(): void
    {
        $this->person($this->acme);
        $here = $this->signIn();
        $there = $this->signIn();
        $change = fn (string $current) => $this->as($here['access'], 'POST', '/auth/password/change', ['current_password' => $current, 'password' => self::NEW_PASSWORD]);

        $change('wrong')->assertStatus(422);
        $change(self::PASSWORD)->assertNoContent();

        $this->as($here['access'], 'GET', '/me')->assertOk();
        $this->as($there['access'], 'GET', '/me')->assertUnauthorized();
    }

    public function test_a_person_sees_and_ends_only_their_own_sessions(): void
    {
        $this->person($this->acme);
        $this->person($this->acme, ['email' => 'karim@x.test']);
        $mine = $this->signIn();
        $phone = $this->login(extra: ['device_name' => 'Phone'])->json('access_token');
        $theirs = $this->signIn('karim@x.test');

        $list = $this->as($mine['access'], 'GET', '/me/sessions')->assertOk()->assertJsonCount(2, 'data');
        $this->assertCount(1, array_filter(array_column($list->json('data'), 'current')));
        $phoneId = array_column($list->json('data'), 'id', 'device_name')['Phone'];

        $this->as($theirs['access'], 'DELETE', "/me/sessions/{$phoneId}")->assertNotFound();
        $this->as($theirs['access'], 'DELETE', '/me/sessions/not-an-id')->assertNotFound();
        $this->as($mine['access'], 'DELETE', "/me/sessions/{$phoneId}")->assertNoContent();
        $this->as($phone, 'GET', '/me')->assertUnauthorized();

        $this->signIn();
        $this->as($mine['access'], 'DELETE', '/me/sessions')->assertNoContent();
        $this->as($mine['access'], 'GET', '/me/sessions')->assertJsonCount(1, 'data');
        $this->as($theirs['access'], 'GET', '/me')->assertOk();
    }

    public function test_the_other_companies_of_a_person_are_listed(): void
    {
        $account = $this->person($this->acme);
        DB::table('memberships')->insert(['tenant_id' => $this->other, 'account_id' => $account, 'login_email' => 'rina@x.test', 'status' => 'active']);

        $this->as($this->signIn()['access'], 'GET', '/me/companies')->assertOk()
            ->assertExactJson(['data' => [['id' => $this->acme, 'name' => 'Acme', 'host' => 'acme.example.test'], ['id' => $this->other, 'name' => 'Other', 'host' => 'other.example.test']]]);
    }

    private function resetToken(): string
    {
        $this->postJson($this->url('/auth/password/forgot'), ['identifier' => 'rina@x.test'])->assertStatus(202);

        return $this->mailed(ResetPasswordMail::class);
    }

    /**
     * The token is in the fragment of the link, which browsers do not send to servers or log.
     *
     * @param  class-string  $mailable
     */
    private function mailed(string $mailable): string
    {
        $mail = Mail::sent($mailable)->last();
        $this->assertStringStartsWith('http://acme.', $mail->link);
        $this->assertStringContainsString('#token=', $mail->link);

        return explode('#token=', $mail->link)[1];
    }
}
