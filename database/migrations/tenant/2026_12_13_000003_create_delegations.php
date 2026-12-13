<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE core.delegations (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                from_user_id uuid NOT NULL REFERENCES core.users ON DELETE CASCADE,
                to_user_id uuid NOT NULL REFERENCES core.users ON DELETE CASCADE,
                permissions jsonb NOT NULL CHECK (jsonb_typeof(permissions) = 'array'),
                starts_at timestamptz NOT NULL DEFAULT now(),
                ends_at timestamptz NOT NULL,
                reason varchar(500) NOT NULL,
                revoked_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                CHECK (from_user_id <> to_user_id),
                CHECK (ends_at > starts_at)
            );
            CREATE INDEX delegations_to ON core.delegations (to_user_id) WHERE revoked_at IS NULL;
            CREATE INDEX delegations_from ON core.delegations (from_user_id);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE core.delegations;');
    }
};
