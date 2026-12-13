<?php

namespace Tests\Feature\Central;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigrationsTest extends TestCase
{
    use DatabaseMigrations;

    public function test_central_migrations_roll_back_and_apply_again(): void
    {
        $tables = ['tenants', 'domains', 'tenant_state_changes', 'accounts', 'memberships', 'landlord_users', 'provisioning_runs', 'provisioning_steps',
            'sessions', 'refresh_tokens', 'mfa_factors', 'recovery_codes', 'one_time_tokens', 'audit_log', 'failed_jobs'];

        $this->assertSame(0, Artisan::call('migrate:rollback'));
        foreach ($tables as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }

        $this->assertSame(0, Artisan::call('migrate'));
        foreach ($tables as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
    }
}
