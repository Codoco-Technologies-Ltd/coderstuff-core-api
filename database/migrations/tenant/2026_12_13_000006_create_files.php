<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // What is stored, and who put it there. The bytes are in object storage under the company's folder.
        DB::unprepared(<<<'SQL'
            CREATE TABLE core.files (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                name varchar(255) NOT NULL,
                mime varchar(127) NOT NULL,
                size bigint NOT NULL CHECK (size >= 0),
                sha256 char(64) NOT NULL,
                uploaded_by uuid NOT NULL REFERENCES core.users,
                created_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE INDEX files_uploaded_by ON core.files (uploaded_by);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE core.files;');
    }
};
