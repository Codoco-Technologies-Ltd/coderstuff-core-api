<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE provisioning_runs (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                tenant_id uuid NOT NULL REFERENCES tenants,
                status varchar(10) NOT NULL CHECK (status IN ('running','succeeded','failed')),
                attempt integer NOT NULL DEFAULT 1,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (tenant_id, attempt)
            );
            CREATE UNIQUE INDEX provisioning_runs_one_running ON provisioning_runs (tenant_id) WHERE status = 'running';

            CREATE TABLE provisioning_steps (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                run_id uuid NOT NULL REFERENCES provisioning_runs,
                name varchar(40) NOT NULL,
                status varchar(10) NOT NULL CHECK (status IN ('running','succeeded','failed')),
                error text,
                started_at timestamptz NOT NULL DEFAULT now(),
                finished_at timestamptz,
                UNIQUE (run_id, name)
            );
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE provisioning_steps, provisioning_runs;');
    }
};
