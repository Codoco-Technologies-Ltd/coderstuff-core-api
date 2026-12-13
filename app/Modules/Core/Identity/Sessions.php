<?php

namespace App\Modules\Core\Identity;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * A short signed access token plus a refresh token that is replaced on every use.
 * The session row is checked on every request, so signing out and suspension take effect at once.
 */
class Sessions
{
    private const ACCESS_MINUTES = 15;

    private const REFRESH_DAYS = 30;

    public function __construct(private readonly Identity $identity) {}

    /** @return array{access_token: string, refresh_token: string, expires_in: int} */
    public function start(string $accountId, Request $request): array
    {
        $sessionId = (string) $this->identity->db()->table('sessions')->insertGetId([
            'account_id' => $accountId,
            'tenant_id' => $this->identity->tenantId(),
            'device_name' => Str::limit($request->string('device_name')->toString(), 97) ?: null,
            'user_agent' => Str::limit((string) $request->userAgent(), 497) ?: null,
            'ip' => $request->ip(),
            'expires_at' => now()->addDays(self::REFRESH_DAYS),
        ]);
        $this->identity->audit('session.started', $accountId, $sessionId);

        return $this->issue($sessionId, $accountId);
    }

    /** @return array{access_token: string, refresh_token: string, expires_in: int}|null */
    public function refresh(string $token): ?array
    {
        $db = $this->identity->db();
        $found = $db->table('refresh_tokens')
            ->join('sessions', 'sessions.id', '=', 'refresh_tokens.session_id')
            // A token presented at another company is simply unknown there, and left untouched.
            ->where('sessions.tenant_id', $this->identity->tenantId())
            ->where('refresh_tokens.token_hash', Identity::hash($token))
            ->first(['refresh_tokens.id', 'refresh_tokens.expires_at', 'sessions.id as session_id', 'sessions.account_id', 'sessions.revoked_at']);

        if ($found === null || $found->revoked_at !== null || now()->greaterThan($found->expires_at)) {
            return null;
        }

        if ($this->identity->member($found->account_id) === null) {
            return null;
        }

        // One statement decides who used it first. A second use means someone else holds a copy.
        if ($db->table('refresh_tokens')->where('id', $found->id)->whereNull('used_at')->update(['used_at' => now()]) === 0) {
            $this->revoke($found->account_id, $found->session_id);
            $this->identity->audit('session.reuse_detected', $found->account_id, $found->session_id);

            return null;
        }

        $db->table('sessions')->where('id', $found->session_id)
            ->update(['last_seen_at' => now(), 'expires_at' => now()->addDays(self::REFRESH_DAYS)]);

        return $this->issue($found->session_id, $found->account_id);
    }

    /** Who an access token stands for at this company, or null. */
    public function user(?string $token): ?SignedIn
    {
        if ($token === null) {
            return null;
        }

        JWT::$timestamp = now()->getTimestamp();

        try {
            // The key fixes the algorithm: the token's own header cannot choose it.
            $claims = JWT::decode($token, new Key(base64_encode($this->publicKey()), 'EdDSA'));
        } catch (Throwable) {
            return null;
        }

        if (($claims->tid ?? null) !== $this->identity->tenantId() || ($claims->aud ?? null) !== 'company') {
            return null;
        }

        $live = $this->identity->db()->table('sessions')
            ->where('id', $claims->sid)->where('account_id', $claims->sub)
            ->where('tenant_id', $claims->tid)->whereNull('revoked_at')->where('expires_at', '>', now())
            ->exists();
        $member = $live ? $this->identity->member($claims->sub) : null;

        return $member === null ? null : new SignedIn($claims->sub, $claims->sid, (bool) $member->is_owner);
    }

    /** One session of the account, or all of them, optionally keeping one. Returns how many ended. */
    public function revoke(string $accountId, ?string $sessionId = null, ?string $except = null, bool $everywhere = false): int
    {
        return $this->identity->db()->table('sessions')
            ->where('account_id', $accountId)
            ->whereNull('revoked_at')
            ->when(! $everywhere, fn ($query) => $query->where('tenant_id', $this->identity->tenantId()))
            ->when($sessionId !== null, fn ($query) => $query->where('id', $sessionId))
            ->when($except !== null, fn ($query) => $query->where('id', '!=', $except))
            ->update(['revoked_at' => now()]);
    }

    /** @return array<string, string> */
    public function jwk(): array
    {
        return [
            'kty' => 'OKP', 'crv' => 'Ed25519', 'alg' => 'EdDSA', 'use' => 'sig',
            'x' => rtrim(strtr(base64_encode($this->publicKey()), '+/', '-_'), '='),
        ];
    }

    /** @return array{access_token: string, refresh_token: string, expires_in: int} */
    private function issue(string $sessionId, string $accountId): array
    {
        $refresh = Identity::secret();
        $this->identity->db()->table('refresh_tokens')->insert([
            'session_id' => $sessionId,
            'token_hash' => Identity::hash($refresh),
            'expires_at' => now()->addDays(self::REFRESH_DAYS),
        ]);

        $now = now()->getTimestamp();
        $access = JWT::encode([
            'sub' => $accountId, 'tid' => $this->identity->tenantId(), 'sid' => $sessionId, 'aud' => 'company',
            'iat' => $now, 'exp' => $now + self::ACCESS_MINUTES * 60,
        ], base64_encode($this->secretKey()), 'EdDSA');

        return ['access_token' => $access, 'refresh_token' => $refresh, 'expires_in' => self::ACCESS_MINUTES * 60];
    }

    /** @return non-empty-string */
    private function secretKey(): string
    {
        $key = base64_decode((string) config('identity.signing_key'), true);

        if ($key === false || $key === '' || strlen($key) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RuntimeException('JWT_SIGNING_KEY is missing or not an Ed25519 key. Run: php artisan identity:key');
        }

        return $key;
    }

    private function publicKey(): string
    {
        return sodium_crypto_sign_publickey_from_secretkey($this->secretKey());
    }
}
