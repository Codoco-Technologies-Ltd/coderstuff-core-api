<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE sessions (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                account_id uuid REFERENCES accounts,
                landlord_user_id uuid REFERENCES landlord_users,
                tenant_id uuid REFERENCES tenants,
                device_name varchar(100),
                user_agent varchar(500),
                ip inet,
                created_at timestamptz NOT NULL DEFAULT now(),
                last_seen_at timestamptz NOT NULL DEFAULT now(),
                expires_at timestamptz NOT NULL,
                revoked_at timestamptz,
                CONSTRAINT sessions_one_owner CHECK ((account_id IS NULL) <> (landlord_user_id IS NULL)),
                CONSTRAINT sessions_account_has_company CHECK ((account_id IS NULL) = (tenant_id IS NULL))
            );
            CREATE INDEX sessions_account ON sessions (account_id, tenant_id) WHERE revoked_at IS NULL;

            CREATE TABLE refresh_tokens (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                session_id uuid NOT NULL REFERENCES sessions,
                token_hash char(64) NOT NULL UNIQUE,
                used_at timestamptz,
                expires_at timestamptz NOT NULL
            );
            CREATE INDEX refresh_tokens_session ON refresh_tokens (session_id);

            CREATE TABLE mfa_factors (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                account_id uuid UNIQUE REFERENCES accounts,
                landlord_user_id uuid UNIQUE REFERENCES landlord_users,
                secret text NOT NULL,
                confirmed_at timestamptz,
                last_used_step bigint NOT NULL DEFAULT 0,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT mfa_factors_one_owner CHECK ((account_id IS NULL) <> (landlord_user_id IS NULL))
            );

            CREATE TABLE recovery_codes (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                factor_id uuid NOT NULL REFERENCES mfa_factors ON DELETE CASCADE,
                code_hash char(64) NOT NULL,
                used_at timestamptz
            );
            CREATE INDEX recovery_codes_factor ON recovery_codes (factor_id);

            CREATE TABLE one_time_tokens (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                purpose varchar(10) NOT NULL CHECK (purpose IN ('verify','reset','invite','mfa')),
                account_id uuid NOT NULL REFERENCES accounts,
                tenant_id uuid NOT NULL REFERENCES tenants,
                token_hash char(64) NOT NULL UNIQUE,
                expires_at timestamptz NOT NULL,
                attempts integer NOT NULL DEFAULT 0,
                used_at timestamptz
            );
            CREATE INDEX one_time_tokens_account ON one_time_tokens (account_id, tenant_id, purpose);

            CREATE TABLE audit_log (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                actor_type varchar(10) NOT NULL CHECK (actor_type IN ('account','landlord','system')),
                actor_id uuid,
                on_behalf_of uuid,
                action varchar(100) NOT NULL,
                tenant_id uuid REFERENCES tenants,
                target varchar(200),
                before jsonb,
                after jsonb,
                ip inet,
                created_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE INDEX audit_log_tenant ON audit_log (tenant_id, created_at);
            CREATE TRIGGER audit_log_append_only BEFORE UPDATE OR DELETE OR TRUNCATE
                ON audit_log FOR EACH STATEMENT EXECUTE FUNCTION reject_change();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE audit_log, one_time_tokens, recovery_codes, mfa_factors, refresh_tokens, sessions;');
    }
};
