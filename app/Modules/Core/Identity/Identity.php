<?php

namespace App\Modules\Core\Identity;

use App\Modules\Core\Tenancy\Tenancy;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;

/** What every part of sign-in shares. All of it lives in the central database. */
class Identity
{
    public function __construct(private readonly Tenancy $tenancy) {}

    public function db(): Connection
    {
        return DB::connection('pgsql');
    }

    public function tenantId(): string
    {
        return $this->tenancy->id() ?? throw new RuntimeException('Sign-in needs a company address.');
    }

    /** The account's membership of the current company, if it may use it right now. */
    public function member(string $accountId): ?stdClass
    {
        /** @var stdClass|null */
        return $this->members()->where('memberships.account_id', $accountId)->first();
    }

    /** Active members of the current company; only owners while it is suspended. */
    public function members(): Builder
    {
        return $this->db()->table('memberships')
            ->join('tenants', 'tenants.id', '=', 'memberships.tenant_id')
            ->where('memberships.tenant_id', $this->tenantId())
            ->where('memberships.status', 'active')
            ->where(fn (Builder $query) => $query->where('tenants.state', '!=', 'suspended')->orWhere('memberships.is_owner', true))
            ->select('memberships.id', 'memberships.account_id', 'memberships.is_owner');
    }

    /**
     * Which membership column an identifier means, and its stored form.
     *
     * @return array{string, string}
     */
    public static function identify(string $identifier): array
    {
        $value = trim($identifier);

        if (str_contains($value, '@')) {
            return ['login_email', Str::lower($value)];
        }

        $digits = (string) preg_replace('/[\s()-]/', '', $value);

        // Local mobile numbers are stored in international form.
        if (preg_match('/^01[3-9]\d{8}$/', $digits) === 1) {
            return ['login_phone', "+88{$digits}"];
        }

        if (preg_match('/^\+[1-9]\d{6,14}$/', $digits) === 1) {
            return ['login_phone', $digits];
        }

        return ['employee_code', Str::lower($value)];
    }

    /** A random secret for the user and the hash to keep. The secret itself is never stored. */
    public static function secret(): string
    {
        return Str::random(64);
    }

    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /** This company's entries in the central log. */
    public function auditTrail(): Builder
    {
        return $this->db()->table('audit_log')->where('tenant_id', $this->tenantId());
    }

    public function audit(string $action, ?string $accountId, ?string $target = null): void
    {
        $this->db()->table('audit_log')->insert([
            'actor_type' => $accountId === null ? 'system' : 'account',
            'actor_id' => $accountId,
            'action' => $action,
            'tenant_id' => $this->tenancy->id(),
            'target' => $target,
            'ip' => request()->ip(),
        ]);
    }
}
