<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- What can be switched on (feature) or counted (limit). Plans and add-ons point here.
            CREATE TABLE entitlements (
                key varchar(40) PRIMARY KEY CHECK (key ~ '^[a-z][a-z0-9_]*$'),
                kind varchar(7) NOT NULL CHECK (kind IN ('feature','limit')),
                unit varchar(10),
                UNIQUE (key, kind)
            );

            CREATE TABLE plans (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                code varchar(40) NOT NULL UNIQUE CHECK (code ~ '^[a-z][a-z0-9-]*$'),
                name varchar(100) NOT NULL,
                trial_days integer NOT NULL DEFAULT 14 CHECK (trial_days >= 0),
                grace_days integer NOT NULL DEFAULT 7 CHECK (grace_days >= 0),
                archived_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            );

            -- A feature is on when its row exists. A limit with no row is zero; a row with no value is unlimited.
            CREATE TABLE plan_entitlements (
                plan_id uuid NOT NULL REFERENCES plans,
                key varchar(40) NOT NULL,
                kind varchar(7) NOT NULL,
                value bigint CHECK (value >= 0),
                PRIMARY KEY (plan_id, key),
                FOREIGN KEY (key, kind) REFERENCES entitlements (key, kind),
                CHECK (kind = 'limit' OR value IS NULL)
            );

            -- Turns a feature on, or raises a limit by `amount` for each one bought.
            CREATE TABLE add_ons (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                code varchar(40) NOT NULL UNIQUE CHECK (code ~ '^[a-z][a-z0-9-]*$'),
                name varchar(100) NOT NULL,
                key varchar(40) NOT NULL,
                kind varchar(7) NOT NULL,
                amount bigint CHECK (amount > 0),
                archived_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                FOREIGN KEY (key, kind) REFERENCES entitlements (key, kind),
                CHECK ((kind = 'limit') = (amount IS NOT NULL))
            );

            CREATE TABLE tenant_add_ons (
                tenant_id uuid NOT NULL REFERENCES tenants,
                add_on_id uuid NOT NULL REFERENCES add_ons,
                quantity integer NOT NULL CHECK (quantity > 0),
                created_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (tenant_id, add_on_id)
            );

            ALTER TABLE tenants ADD plan_id uuid REFERENCES plans;
            CREATE INDEX tenants_plan ON tenants (plan_id);

            INSERT INTO entitlements (key, kind, unit) VALUES
                ('forms', 'feature', NULL),
                ('storage_mb', 'limit', 'MB'),
                ('users', 'limit', NULL),
                ('employees', 'limit', NULL),
                ('devices', 'limit', NULL),
                ('ai_credit', 'limit', NULL);

            INSERT INTO plans (code, name) VALUES ('standard', 'Standard');
            INSERT INTO plan_entitlements (plan_id, key, kind, value)
                SELECT plans.id, v.key, v.kind, v.value
                FROM plans, (VALUES ('forms', 'feature', NULL::bigint), ('storage_mb', 'limit', 5120),
                    ('users', 'limit', 50), ('employees', 'limit', 50), ('devices', 'limit', 5)) AS v (key, kind, value)
                WHERE plans.code = 'standard';
            -- Companies made before plans existed.
            UPDATE tenants SET plan_id = (SELECT id FROM plans WHERE code = 'standard');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE tenants DROP plan_id;
            DROP TABLE tenant_add_ons, add_ons, plan_entitlements, plans, entitlements;
            SQL);
    }
};
