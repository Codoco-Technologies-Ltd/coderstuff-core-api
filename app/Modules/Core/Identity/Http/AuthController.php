<?php

namespace App\Modules\Core\Identity\Http;

use App\Modules\Core\Identity\Identity;
use App\Modules\Core\Identity\Links;
use App\Modules\Core\Identity\Mfa;
use App\Modules\Core\Identity\Sessions;
use App\Modules\Core\Identity\SignedIn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Hash;
use stdClass;

class AuthController
{
    private const COOKIE = 'refresh_token';

    public function __construct(
        private readonly Identity $identity,
        private readonly Sessions $sessions,
        private readonly Mfa $mfa,
        private readonly Links $links,
    ) {}

    public function login(Request $request): JsonResponse
    {
        $input = $request->validate([
            'identifier' => ['required', 'string', 'max:254'],
            'password' => ['required', 'string', 'max:200'],
            'device_name' => ['nullable', 'string', 'max:100'],
            'client' => ['nullable', 'in:web,mobile'],
        ]);
        [$column, $value] = Identity::identify($input['identifier']);
        $key = 'login:'.$this->identity->tenantId().':'.Identity::hash("{$column}:{$value}");
        Attempts::take($key);

        // Written out so that no input can become part of the SQL.
        $matches = match ($column) {
            'login_email' => 'lower(memberships.login_email) = ?',
            'login_phone' => 'memberships.login_phone = ?',
            default => 'lower(memberships.employee_code) = ?',
        };
        /** @var stdClass|null $account */
        $account = $this->identity->db()->table('memberships')->join('accounts', 'accounts.id', '=', 'memberships.account_id')
            ->where('memberships.tenant_id', $this->identity->tenantId())
            ->whereRaw($matches, [$value])
            ->first(['accounts.id', 'accounts.password_hash']);

        // Checked even for nobody, so an unknown identifier takes as long as a wrong password.
        $right = Hash::check($input['password'], $account->password_hash ?? $this->decoy());
        // Also per person and caller, or each extra company and identifier would give that caller more guesses. Refused
        // like a wrong password so it says nothing about who exists; by caller so outsiders cannot lock anyone out.
        $mine = $account === null ? null : "login-account:{$account->id}:{$request->ip()}";
        $right = ($mine === null || Attempts::allow($mine, 10)) && $right;
        $member = $right && $account !== null ? $this->identity->member($account->id) : null;

        if ($member === null) {
            $this->identity->audit('login.refused', $account?->id);
            abort(Problem::response(422, 'invalid_credentials', 'refused'));
        }

        Attempts::clear($key);
        Attempts::clear("login-account:{$member->account_id}:{$request->ip()}");

        if ($this->mfa->enabled($member->account_id)) {
            return new JsonResponse([
                'mfa_required' => true,
                'challenge' => $this->links->create('mfa', $member->account_id, $this->identity->tenantId(), 5),
            ]);
        }

        return $this->signedIn($request, $this->sessions->start($member->account_id, $request), $member->is_owner);
    }

    public function mfa(Request $request): JsonResponse
    {
        $input = $request->validate([
            'challenge' => ['required', 'string', 'max:100'],
            'code' => ['required', 'string', 'max:20'],
            'device_name' => ['nullable', 'string', 'max:100'],
            'client' => ['nullable', 'in:web,mobile'],
        ]);
        $challenge = $this->links->find('mfa', $input['challenge']);
        abort_if($challenge === null, Problem::response(422, 'invalid_code', 'bad_code'));

        // Counted per person, so asking for a new challenge does not give new guesses.
        $key = "mfa:{$challenge->account_id}";
        Attempts::take($key);

        $member = $this->identity->member($challenge->account_id);

        if ($member === null || ! $this->mfa->check($challenge->account_id, $input['code']) || ! $this->links->spend($challenge->id)) {
            $this->identity->audit('mfa.refused', $challenge->account_id);
            abort(Problem::response(422, 'invalid_code', 'bad_code'));
        }

        Attempts::clear($key);

        return $this->signedIn($request, $this->sessions->start($member->account_id, $request), false);
    }

    public function refresh(Request $request): JsonResponse
    {
        [$token, $fromCookie] = $this->refreshToken($request);
        $tokens = $token === null ? null : $this->sessions->refresh($token);

        if ($tokens === null) {
            return Problem::response(401, 'session_ended', 'refused')->withoutCookie(self::COOKIE, '/v1/auth');
        }

        // A token that arrived as a cookie goes back as one, so page scripts never see it.
        return $this->tokens($tokens, $fromCookie, []);
    }

    public function logout(): Response
    {
        $user = SignedIn::current();
        $this->sessions->revoke($user->accountId, $user->sessionId);
        $this->identity->audit('session.ended', $user->accountId, $user->sessionId);

        return response()->noContent()->withoutCookie(self::COOKIE, '/v1/auth');
    }

    /** @param array{access_token: string, refresh_token: string, expires_in: int} $tokens */
    private function signedIn(Request $request, array $tokens, bool $isOwner): JsonResponse
    {
        // Owners must use two-step sign-in; until they set it up, little else is allowed.
        return $this->tokens($tokens, $request->input('client') !== 'mobile', $isOwner ? ['mfa_setup_required' => true] : []);
    }

    /**
     * @param  array{access_token: string, refresh_token: string, expires_in: int}  $tokens
     * @param  array<string, bool>  $extra
     */
    private function tokens(array $tokens, bool $asCookie, array $extra): JsonResponse
    {
        if (! $asCookie) {
            return new JsonResponse([...$tokens, ...$extra]);
        }

        $refresh = $tokens['refresh_token'];
        unset($tokens['refresh_token']);

        // No domain: the cookie goes back to this company's address only.
        return (new JsonResponse([...$tokens, ...$extra]))
            ->withCookie(Cookie::make(self::COOKIE, $refresh, 60 * 24 * 30, '/v1/auth', null, true, true, false, 'strict'));
    }

    /** @return array{?string, bool} the token and whether it came as a cookie */
    private function refreshToken(Request $request): array
    {
        $cookie = $request->cookies->get(self::COOKIE);

        if (! is_string($cookie)) {
            $body = $request->input('refresh_token');

            return [is_string($body) ? $body : null, false];
        }

        return [$cookie, true];
    }

    private function decoy(): string
    {
        // Kept in the cache: making it on each request would give an unknown identifier away by taking twice as long.
        return Cache::rememberForever('decoy-password-hash', fn (): string => Hash::make(Identity::secret()));
    }
}
