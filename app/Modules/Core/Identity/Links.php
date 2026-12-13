<?php

namespace App\Modules\Core\Identity;

use App\Modules\Core\Identity\Mail\InvitationMail;
use App\Modules\Core\Identity\Mail\ResetPasswordMail;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use stdClass;

/** Single-use links and challenges. Only the hash of each token is kept. */
class Links
{
    public function __construct(private readonly Identity $identity) {}

    /** Replaces any earlier unused token of the same purpose. */
    public function create(string $purpose, string $accountId, string $tenantId, int $minutes): string
    {
        $token = Identity::secret();
        $tokens = $this->identity->db()->table('one_time_tokens');
        (clone $tokens)->where(['purpose' => $purpose, 'account_id' => $accountId, 'tenant_id' => $tenantId])
            ->whereNull('used_at')->update(['used_at' => now()]);
        $tokens->insert([
            'purpose' => $purpose, 'account_id' => $accountId, 'tenant_id' => $tenantId,
            'token_hash' => Identity::hash($token), 'expires_at' => now()->addMinutes($minutes),
        ]);

        return $token;
    }

    /** An unused, unexpired token of the current company. */
    public function find(string $purpose, string $token): ?stdClass
    {
        /** @var stdClass|null */
        return $this->identity->db()->table('one_time_tokens')
            ->where('token_hash', Identity::hash($token))->where('purpose', $purpose)
            ->where('tenant_id', $this->identity->tenantId())
            ->whereNull('used_at')->where('expires_at', '>', now())
            ->first();
    }

    /** True for the one caller that spends it. */
    public function spend(int $id): bool
    {
        return $this->identity->db()->table('one_time_tokens')->where('id', $id)->whereNull('used_at')->update(['used_at' => now()]) === 1;
    }

    /** Works outside a company too: the command that creates one sends the first invitation. */
    public function invite(string $tenantId, string $accountId): void
    {
        $member = $this->identity->db()->table('memberships')
            ->join('tenants', 'tenants.id', '=', 'memberships.tenant_id')
            ->where('memberships.tenant_id', $tenantId)->where('memberships.account_id', $accountId)
            ->first(['memberships.login_email', 'tenants.name']);

        if ($member === null || $member->login_email === null) {
            throw new RuntimeException('Only a member with an email can be invited by email.');
        }

        $link = $this->url($tenantId, '/invitation', $this->create('invite', $accountId, $tenantId, 60 * 24 * 7));
        Mail::to($member->login_email)->send(new InvitationMail($member->name, $link));
    }

    public function reset(string $accountId, string $email): void
    {
        $token = $this->create('reset', $accountId, $this->identity->tenantId(), 60);
        Mail::to($email)->send(new ResetPasswordMail($this->url($this->identity->tenantId(), '/reset-password', $token)));
    }

    /** The address comes from the domains table, never from the request. The token goes in the fragment, out of logs. */
    private function url(string $tenantId, string $path, string $token): string
    {
        $host = $this->identity->db()->table('domains')->where('tenant_id', $tenantId)
            ->whereNotNull('verified_at')->orderByDesc('is_primary')->value('host');

        if (! is_string($host)) {
            throw new RuntimeException('The company has no address yet.');
        }

        return str_replace('{host}', $host, (string) config('identity.link_base')).$path.'#token='.$token;
    }
}
