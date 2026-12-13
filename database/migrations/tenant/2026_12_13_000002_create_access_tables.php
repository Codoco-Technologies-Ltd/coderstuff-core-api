<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- Copied from the modules' code on every deploy.
            CREATE TABLE core.permissions (
                key varchar(100) PRIMARY KEY,
                module varchar(40) NOT NULL,
                description varchar(200) NOT NULL,
                sensitive boolean NOT NULL DEFAULT false
            );

            CREATE TABLE core.roles (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                key varchar(40) UNIQUE,
                name varchar(100) NOT NULL,
                is_system boolean NOT NULL DEFAULT false,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CHECK (is_system = (key IS NOT NULL))
            );
            CREATE UNIQUE INDEX roles_name ON core.roles (lower(name));

            CREATE TABLE core.role_permissions (
                role_id uuid NOT NULL REFERENCES core.roles ON DELETE CASCADE,
                permission varchar(100) NOT NULL REFERENCES core.permissions ON DELETE CASCADE,
                scope varchar(10) NOT NULL CHECK (scope IN ('self','reports','team','department','branch','company','tenant')),
                PRIMARY KEY (role_id, permission)
            );
            CREATE INDEX role_permissions_permission ON core.role_permissions (permission);

            CREATE TABLE core.role_assignments (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                user_id uuid NOT NULL REFERENCES core.users ON DELETE CASCADE,
                role_id uuid NOT NULL REFERENCES core.roles,
                units jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(units) = 'array'),
                expires_at timestamptz,
                reason varchar(500),
                granted_by uuid REFERENCES core.users ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (user_id, role_id),
                CHECK (expires_at IS NULL OR reason IS NOT NULL)
            );
            CREATE INDEX role_assignments_role ON core.role_assignments (role_id);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE core.role_assignments, core.role_permissions, core.roles, core.permissions;');
    }
};
