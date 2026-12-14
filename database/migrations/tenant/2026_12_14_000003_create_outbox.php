<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- Events for other services, waiting to be sent or already sent. The id is the event's id.
            -- shortcut: sent rows are kept for replay; prune them when the table's size matters.
            CREATE TABLE core.outbox (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                type varchar(100) NOT NULL CHECK (type ~ '^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$'),
                version smallint NOT NULL CHECK (version > 0),
                data jsonb NOT NULL CHECK (jsonb_typeof(data) = 'object'),
                occurred_at timestamptz NOT NULL DEFAULT now(),
                sent_at timestamptz
            );
            CREATE INDEX outbox_unsent ON core.outbox (id) WHERE sent_at IS NULL;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE core.outbox;');
    }
};
