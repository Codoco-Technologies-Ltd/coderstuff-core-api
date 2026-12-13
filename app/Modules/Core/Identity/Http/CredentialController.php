<?php

namespace App\Modules\Core\Identity\Http;

use App\Modules\Core\Identity\Identity;
use App\Modules\Core\Identity\Links;
use App\Modules\Core\Identity\Sessions;
use App\Modules\Core\Identity\SignedIn;
use App\Modules\Core\Tenancy\Tenancy;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use stdClass;

use function Illuminate\Support\defer;

/** Passwords and invitations. */
class CredentialController
{
    public function __construct(
        private readonly Identity $identity,
        private readonly Sessions $sessions,
        private readonly Links $links,
    ) {}

    /** The answer is the same whether or not anyone is found, and the email is sent after it. */
    public function forgot(Request $request): JsonResponse
    {
        $input = $request->validate(['identifier' => ['required', 'string', 'max:254']]);
        [$column, $email] = Identity::identify($input['identifier']);

        /** @var stdClass|null $member */
        $member = $column !== 'login_email' ? null : $this->identity->db()->table('memberships')
            ->join('accounts', 'accounts.id', '=', 'memberships.account_id')
            ->where('memberships.tenant_id', $this->identity->tenantId())
            ->whereRaw('lower(memberships.login_email) = ?', [$email])
            ->first(['accounts.id', 'accounts.email', 'accounts.email_verified_at', 'accounts.password_hash', 'memberships.status']);
        $tenantId = $this->identity->tenantId();
        // At most three emails a quarter hour to one address; the answer does not change.
        $allowed = RateLimiter::attempt('forgot:'.Identity::hash($email), 3, fn () => true, 900);
        $member = $allowed ? $member : null;

        if ($member !== null && $member->status === 'invited' && $member->password_hash === null) {
            defer(fn () => $this->links->invite($tenantId, $member->id));
        } elseif ($member !== null && $member->email_verified_at !== null && $member->status === 'active') {
            // To the address the person proved, not the one a company typed in.
            $reset = [$member->id, $member->email];
            defer(fn () => app(Tenancy::class)->run($tenantId, fn () => $this->links->reset(...$reset)));
        }

        return new JsonResponse((object) [], 202);
    }

    public function reset(Request $request): Response
    {
        $input = $request->validate(['token' => ['required', 'string', 'max:100'], 'password' => $this->rules()]);
        $link = $this->links->find('reset', $input['token']);

        if ($link === null || ! $this->links->spend($link->id)) {
            abort(Problem::response(422, 'invalid_link', 'bad_link', 'token'));
        }

        $this->setPassword($link->account_id, $input['password']);
        $this->sessions->revoke($link->account_id, everywhere: true);
        $this->identity->audit('password.reset', $link->account_id);

        return response()->noContent();
    }

    public function change(Request $request): Response
    {
        $input = $request->validate(['current_password' => ['required', 'string', 'max:200'], 'password' => $this->rules()]);
        $user = SignedIn::current();
        Attempts::take("password:{$user->accountId}", 10);
        abort_unless($this->passwordIs($user->accountId, $input['current_password']), Problem::response(422, 'wrong_password', 'current_password', 'current_password'));

        $this->setPassword($user->accountId, $input['password']);
        $this->sessions->revoke($user->accountId, except: $user->sessionId, everywhere: true);
        $this->identity->audit('password.changed', $user->accountId);

        return response()->noContent();
    }

    /**
     * A new person chooses a password, and the emailed link proves the address. Someone who already has a
     * password must give it: an invitation never changes an existing account.
     */
    public function accept(Request $request): Response
    {
        $input = $request->validate(['token' => ['required', 'string', 'max:100'], 'password' => ['required', 'string', 'max:200']]);
        $link = $this->links->find('invite', $input['token']);
        abort_if($link === null, Problem::response(422, 'invalid_link', 'bad_link', 'token'));

        /** @var stdClass $account the token's foreign key guarantees it */
        $account = $this->identity->db()->table('accounts')->where('id', $link->account_id)->first(['password_hash', 'email']);
        $membership = $this->identity->db()->table('memberships')
            ->where('account_id', $link->account_id)->where('tenant_id', $link->tenant_id)->where('status', 'invited');
        $isNew = $account->password_hash === null;

        if ($isNew) {
            $request->validate(['password' => $this->rules()]);
        } else {
            Attempts::take("accept:{$link->account_id}");
            abort_unless(Hash::check($input['password'], $account->password_hash), Problem::response(422, 'wrong_password', 'current_password', 'password'));
        }

        abort_unless($this->links->spend($link->id), Problem::response(422, 'invalid_link', 'bad_link', 'token'));

        try {
            $this->identity->db()->transaction(function () use ($link, $membership, $account, $input, $isNew): void {
                $login = (clone $membership)->value('login_email');

                if ($isNew) {
                    $this->setPassword($link->account_id, $input['password']);
                }

                // For a new person the link reached this address and they chose the password: the address is proven and
                // the account is their own. An existing account is never changed.
                if ($isNew && $login !== null && $account->email !== null && strcasecmp($login, $account->email) === 0) {
                    $this->identity->db()->table('accounts')->where('id', $link->account_id)->whereNull('email_verified_at')
                        ->update(['email_verified_at' => now(), 'managed_by_tenant_id' => null, 'updated_at' => now()]);
                }

                $membership->update(['status' => 'active', 'updated_at' => now()]);
            });
        } catch (UniqueConstraintViolationException) {
            abort(Problem::response(409, 'email_in_use', 'bad_link', 'token'));
        }

        $this->identity->audit('invitation.accepted', $link->account_id);

        return response()->noContent();
    }

    /** @return list<mixed> */
    private function rules(): array
    {
        // Length and not on a breached list; rules about symbols make passwords worse, not better.
        return ['required', 'string', 'max:200', Password::min(10)->uncompromised()];
    }

    private function passwordIs(string $accountId, string $password): bool
    {
        $hash = $this->identity->db()->table('accounts')->where('id', $accountId)->value('password_hash');

        return is_string($hash) && Hash::check($password, $hash);
    }

    private function setPassword(string $accountId, string $password): void
    {
        $this->identity->db()->table('accounts')->where('id', $accountId)->update([
            'password_hash' => Hash::make($password), 'must_change_password' => false, 'updated_at' => now(),
        ]);
    }
}
