<?php

namespace App\Modules\Core\Identity;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use stdClass;

/** Authenticator-app codes and one-time recovery codes. */
class Mfa
{
    public function __construct(private readonly Identity $identity, private readonly Google2FA $totp) {}

    public function enabled(string $accountId): bool
    {
        return $this->identity->db()->table('mfa_factors')->where('account_id', $accountId)->whereNotNull('confirmed_at')->exists();
    }

    /** Replaces an unconfirmed attempt. The secret is returned once, for the app to scan. */
    public function begin(string $accountId): string
    {
        $secret = $this->totp->generateSecretKey(32);
        $this->identity->db()->table('mfa_factors')->where('account_id', $accountId)->whereNull('confirmed_at')->delete();
        $this->identity->db()->table('mfa_factors')->insert(['account_id' => $accountId, 'secret' => Crypt::encryptString($secret)]);

        return $secret;
    }

    public function url(string $label, string $secret): string
    {
        return $this->totp->getQRCodeUrl((string) config('app.name'), $label, $secret);
    }

    /**
     * Turns it on once the app has shown a right code.
     *
     * @return list<string>|null the recovery codes, shown this once
     */
    public function confirm(string $accountId, string $code): ?array
    {
        /** @var stdClass|null $factor */
        $factor = $this->identity->db()->table('mfa_factors')->where('account_id', $accountId)->whereNull('confirmed_at')->first();

        if ($factor === null || ! $this->spendCode($factor, $code)) {
            return null;
        }

        $codes = array_map(fn (): string => Str::lower(Str::random(5).'-'.Str::random(5)), range(1, 10));
        $this->identity->db()->table('mfa_factors')->where('id', $factor->id)->update(['confirmed_at' => now()]);
        $this->identity->db()->table('recovery_codes')->insert(array_map(
            fn (string $plain): array => ['factor_id' => $factor->id, 'code_hash' => Identity::hash($plain)],
            $codes,
        ));

        return $codes;
    }

    /** An app code not used before, or an unused recovery code. */
    public function check(string $accountId, string $code): bool
    {
        /** @var stdClass|null $factor */
        $factor = $this->identity->db()->table('mfa_factors')->where('account_id', $accountId)->whereNotNull('confirmed_at')->first();

        if ($factor === null) {
            return false;
        }

        if (preg_match('/^\d{6}$/', $code) === 1) {
            return $this->spendCode($factor, $code);
        }

        return $this->identity->db()->table('recovery_codes')
            ->where('factor_id', $factor->id)->where('code_hash', Identity::hash(Str::lower(trim($code))))
            ->whereNull('used_at')->update(['used_at' => now()]) === 1;
    }

    public function remove(string $accountId): void
    {
        $this->identity->db()->table('mfa_factors')->where('account_id', $accountId)->delete();
    }

    private function spendCode(stdClass $factor, string $code): bool
    {
        // One step either side allows for a phone clock that is slightly off.
        $step = $this->totp->verifyKeyNewer(
            Crypt::decryptString($factor->secret), $code, (int) $factor->last_used_step, 1, intdiv((int) now()->timestamp, 30),
        );

        // The condition makes a code work once even if two requests arrive together.
        return is_int($step) && $this->identity->db()->table('mfa_factors')
            ->where('id', $factor->id)->where('last_used_step', '<', $step)->update(['last_used_step' => $step]) === 1;
    }
}
