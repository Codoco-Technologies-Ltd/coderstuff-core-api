<?php

namespace App\Modules\Core\Identity\Http;

use App\Modules\Core\Identity\Identity;
use App\Modules\Core\Identity\Mfa;
use App\Modules\Core\Identity\Sessions;
use App\Modules\Core\Identity\SignedIn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** The signed-in person: who they are, where they are signed in, and two-step sign-in. */
class AccountController
{
    public function __construct(
        private readonly Identity $identity,
        private readonly Sessions $sessions,
        private readonly Mfa $mfa,
    ) {}

    public function me(): JsonResponse
    {
        $user = SignedIn::current();
        $id = $user->accountId;
        $enabled = $this->mfa->enabled($id);

        return new JsonResponse([
            'account' => $this->identity->db()->table('accounts')->where('id', $id)->first(['id', 'name', 'email', 'phone']),
            'company' => $this->identity->db()->table('tenants')->where('id', $this->identity->tenantId())
                ->first(['id', 'name', 'slug', 'state', 'timezone', 'locale', 'currency_code']),
            'is_owner' => $user->isOwner,
            'mfa_enabled' => $enabled,
            'mfa_setup_required' => $user->isOwner && ! $enabled,
        ]);
    }

    public function companies(): JsonResponse
    {
        return new JsonResponse(['data' => $this->identity->db()->table('memberships')
            ->join('tenants', 'tenants.id', '=', 'memberships.tenant_id')
            ->join('domains', fn ($join) => $join->on('domains.tenant_id', '=', 'tenants.id')->where('domains.is_primary', true))
            ->where('memberships.account_id', SignedIn::current()->accountId)->where('memberships.status', 'active')
            ->whereIn('tenants.state', ['trial', 'active', 'past_due', 'grace', 'suspended'])
            ->orderBy('tenants.name')->get(['tenants.id', 'tenants.name', 'domains.host'])]);
    }

    public function sessions(): JsonResponse
    {
        $current = SignedIn::current()->sessionId;

        return new JsonResponse(['data' => $this->identity->db()->table('sessions')
            ->where('account_id', SignedIn::current()->accountId)->where('tenant_id', $this->identity->tenantId())
            ->whereNull('revoked_at')->where('expires_at', '>', now())
            ->orderByDesc('last_seen_at')->limit(100)
            ->get(['id', 'device_name', 'user_agent', 'ip', 'created_at', 'last_seen_at'])
            ->map(function (object $session) use ($current): array {
                /** @var object{id: string, created_at: string, last_seen_at: string} $session */
                return [
                    ...(array) $session,
                    // As browsers and apps read a time without guessing.
                    'created_at' => Carbon::parse($session->created_at)->toIso8601ZuluString(),
                    'last_seen_at' => Carbon::parse($session->last_seen_at)->toIso8601ZuluString(),
                    'current' => $session->id === $current,
                ];
            })]);
    }

    public function endSession(string $session): Response
    {
        abort_unless(Str::isUuid($session) && $this->sessions->revoke(SignedIn::current()->accountId, $session) === 1, 404);
        $this->identity->audit('session.ended', SignedIn::current()->accountId, $session);

        return response()->noContent();
    }

    public function endOtherSessions(): Response
    {
        $this->sessions->revoke(SignedIn::current()->accountId, except: SignedIn::current()->sessionId);
        $this->identity->audit('session.ended_others', SignedIn::current()->accountId);

        return response()->noContent();
    }

    public function startMfa(Request $request): JsonResponse
    {
        $this->requirePassword($request);
        abort_if($this->mfa->enabled(SignedIn::current()->accountId), Problem::response(409, 'mfa_already_on', 'mfa_on'));

        $id = SignedIn::current()->accountId;
        $secret = $this->mfa->begin($id);
        $label = $this->identity->db()->table('accounts')->where('id', $id)->selectRaw('coalesce(email, name) as label')->value('label');

        return new JsonResponse(['secret' => $secret, 'otpauth_url' => $this->mfa->url(is_string($label) ? $label : $id, $secret)]);
    }

    public function confirmMfa(Request $request): JsonResponse
    {
        $input = $request->validate(['code' => ['required', 'digits:6']]);
        $user = SignedIn::current();
        Attempts::take("mfa-setup:{$user->accountId}", 10);
        $codes = $this->mfa->confirm($user->accountId, $input['code']);
        abort_if($codes === null, Problem::response(422, 'invalid_code', 'bad_code', 'code'));

        // Sessions that began without the second step do not carry on.
        $this->sessions->revoke($user->accountId, except: $user->sessionId, everywhere: true);
        $this->identity->audit('mfa.enabled', $user->accountId);

        return new JsonResponse(['recovery_codes' => $codes]);
    }

    public function removeMfa(Request $request): Response
    {
        $this->requirePassword($request);
        $this->mfa->remove(SignedIn::current()->accountId);
        $this->identity->audit('mfa.removed', SignedIn::current()->accountId);

        return response()->noContent();
    }

    private function requirePassword(Request $request): void
    {
        $input = $request->validate(['password' => ['required', 'string', 'max:200']]);
        Attempts::take('password:'.SignedIn::current()->accountId, 10);
        $hash = $this->identity->db()->table('accounts')->where('id', SignedIn::current()->accountId)->value('password_hash');
        abort_unless(is_string($hash) && Hash::check($input['password'], $hash), Problem::response(422, 'wrong_password', 'current_password', 'password'));
    }
}
