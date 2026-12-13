<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Tables are always named with their schema: the search path is not reliable behind PgBouncer.
        DB::unprepared(<<<'SQL'
            CREATE SCHEMA core;

            CREATE TABLE core.users (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                account_id uuid NOT NULL UNIQUE,
                name varchar(200) NOT NULL,
                locale varchar(16),
                timezone varchar(64),
                status varchar(10) NOT NULL DEFAULT 'active' CHECK (status IN ('active','suspended','removed')),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            );

            CREATE TABLE core.audit_log (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                actor_type varchar(10) NOT NULL CHECK (actor_type IN ('account','landlord','system')),
                actor_id uuid,
                on_behalf_of uuid,
                action varchar(100) NOT NULL,
                target varchar(200),
                before jsonb,
                after jsonb,
                ip inet,
                created_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE INDEX audit_log_created ON core.audit_log (created_at);

            CREATE FUNCTION core.reject_change() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION '% is append-only', TG_TABLE_NAME USING ERRCODE = 'restrict_violation';
            END $$;
            CREATE TRIGGER audit_log_append_only BEFORE UPDATE OR DELETE OR TRUNCATE
                ON core.audit_log FOR EACH STATEMENT EXECUTE FUNCTION core.reject_change();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP SCHEMA core CASCADE;');
    }
};
