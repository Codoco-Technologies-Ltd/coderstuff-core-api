<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- Which requests go which way. Among those of a type, the lowest priority number that matches wins.
            CREATE TABLE core.approval_pipelines (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                request_type varchar(60) NOT NULL CHECK (request_type ~ '^[a-z][a-z0-9_.]*$'),
                name varchar(200) NOT NULL,
                priority smallint NOT NULL DEFAULT 100 CHECK (priority >= 0),
                conditions jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(conditions) = 'array'),
                steps jsonb NOT NULL CHECK (jsonb_typeof(steps) = 'array' AND jsonb_array_length(steps) > 0),
                version integer NOT NULL DEFAULT 1,
                is_active boolean NOT NULL DEFAULT true,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE UNIQUE INDEX approval_pipelines_name ON core.approval_pipelines (request_type, lower(name));

            -- A request carries its own copy of the steps, so changing the pipeline leaves it as it started.
            CREATE TABLE core.approval_requests (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                type varchar(60) NOT NULL,
                title varchar(200) NOT NULL,
                subject_type varchar(60),
                subject_id uuid,
                facts jsonb NOT NULL DEFAULT '{}',
                pipeline_id uuid REFERENCES core.approval_pipelines ON DELETE SET NULL,
                pipeline_version integer NOT NULL,
                steps jsonb NOT NULL,
                current_step smallint NOT NULL DEFAULT 0,
                status varchar(10) NOT NULL DEFAULT 'pending'
                    CHECK (status IN ('pending','approved','rejected','returned','cancelled')),
                requested_by uuid NOT NULL REFERENCES core.users,
                escalate_at timestamptz,
                decided_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CHECK ((subject_type IS NULL) = (subject_id IS NULL))
            );
            CREATE UNIQUE INDEX approval_requests_waiting ON core.approval_requests (subject_type, subject_id) WHERE status = 'pending';
            CREATE INDEX approval_requests_requester ON core.approval_requests (requested_by, id);
            CREATE INDEX approval_requests_due ON core.approval_requests (escalate_at) WHERE status = 'pending';

            -- Who is asked at each step a request has reached.
            CREATE TABLE core.approval_assignments (
                request_id uuid NOT NULL REFERENCES core.approval_requests ON DELETE CASCADE,
                step smallint NOT NULL,
                user_id uuid NOT NULL REFERENCES core.users,
                escalated boolean NOT NULL DEFAULT false,
                decided_at timestamptz,
                PRIMARY KEY (request_id, step, user_id)
            );
            CREATE INDEX approval_assignments_waiting ON core.approval_assignments (user_id) WHERE decided_at IS NULL;

            -- What happened, in order. No actor means the system.
            CREATE TABLE core.approval_actions (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                request_id uuid NOT NULL REFERENCES core.approval_requests,
                step smallint NOT NULL,
                action varchar(10) NOT NULL CHECK (action IN ('submit','approve','reject','return','comment','cancel','escalate')),
                actor_id uuid REFERENCES core.users,
                on_behalf_of uuid REFERENCES core.users,
                comment varchar(2000),
                created_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE INDEX approval_actions_request ON core.approval_actions (request_id, id);
            CREATE TRIGGER approval_actions_append_only BEFORE UPDATE OR DELETE OR TRUNCATE
                ON core.approval_actions FOR EACH STATEMENT EXECUTE FUNCTION core.reject_change();
            ALTER TABLE core.approval_actions ENABLE ALWAYS TRIGGER approval_actions_append_only;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE core.approval_actions, core.approval_assignments, core.approval_requests, core.approval_pipelines;');
    }
};
