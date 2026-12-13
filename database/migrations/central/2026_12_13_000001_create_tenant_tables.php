<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE tenants (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                slug varchar(63) NOT NULL UNIQUE CHECK (slug ~ '^[a-z0-9]([a-z0-9-]*[a-z0-9])?$'),
                name varchar(200) NOT NULL,
                state varchar(20) NOT NULL DEFAULT 'requested' CHECK (state IN
                    ('requested','on_review','rejected','trial','active','past_due','grace','suspended','cancelled','deleted')),
                country_code char(2) NOT NULL CHECK (country_code ~ '^[A-Z]{2}$'),
                currency_code char(3) NOT NULL CHECK (currency_code ~ '^[A-Z]{3}$'),
                timezone varchar(64) NOT NULL,
                locale varchar(16) NOT NULL,
                -- Set by provisioning. Credentials are never stored here.
                database_server varchar(64),
                database_name varchar(63) UNIQUE,
                trial_ends_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            );

            CREATE TABLE domains (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                tenant_id uuid NOT NULL REFERENCES tenants,
                host varchar(253) NOT NULL UNIQUE CHECK (host = lower(host)),
                kind varchar(10) NOT NULL CHECK (kind IN ('subdomain','custom')),
                verified_at timestamptz,
                is_primary boolean NOT NULL DEFAULT false,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE INDEX domains_tenant ON domains (tenant_id);
            CREATE UNIQUE INDEX domains_one_primary ON domains (tenant_id) WHERE is_primary;

            CREATE TABLE tenant_state_changes (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants,
                from_state varchar(20),
                to_state varchar(20) NOT NULL,
                actor_type varchar(10) NOT NULL CHECK (actor_type IN ('account','landlord','system')),
                actor_id uuid,
                reason text,
                created_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE INDEX tenant_state_changes_tenant ON tenant_state_changes (tenant_id, created_at);

            CREATE OR REPLACE FUNCTION reject_change() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION '% is append-only', TG_TABLE_NAME USING ERRCODE = 'restrict_violation';
            END $$;
            CREATE TRIGGER tenant_state_changes_append_only BEFORE UPDATE OR DELETE OR TRUNCATE
                ON tenant_state_changes FOR EACH STATEMENT EXECUTE FUNCTION reject_change();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE tenant_state_changes, domains, tenants; DROP FUNCTION reject_change();');
    }
};
