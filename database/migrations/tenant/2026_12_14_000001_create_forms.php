<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // A form bound to a record type holds that type's custom fields; one without is filled in by members.
        DB::unprepared(<<<'SQL'
            CREATE TABLE core.forms (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                entity varchar(32) UNIQUE CHECK (entity IN ('company', 'branch', 'department')),
                title varchar(200) NOT NULL,
                fields jsonb NOT NULL,
                is_active boolean NOT NULL DEFAULT true,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE UNIQUE INDEX forms_title ON core.forms (lower(title));

            CREATE TABLE core.form_submissions (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                form_id uuid NOT NULL REFERENCES core.forms,
                answers jsonb NOT NULL,
                submitted_by uuid NOT NULL REFERENCES core.users,
                created_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE INDEX form_submissions_form ON core.form_submissions (form_id, id);

            -- What an answer points at cannot be deleted from under it.
            CREATE TABLE core.form_submission_files (
                submission_id uuid NOT NULL REFERENCES core.form_submissions ON DELETE CASCADE,
                file_id uuid NOT NULL REFERENCES core.files,
                PRIMARY KEY (submission_id, file_id)
            );
            CREATE INDEX form_submission_files_file ON core.form_submission_files (file_id);

            ALTER TABLE core.companies ADD custom_fields jsonb NOT NULL DEFAULT '{}';
            ALTER TABLE core.branches ADD custom_fields jsonb NOT NULL DEFAULT '{}';
            ALTER TABLE core.departments ADD custom_fields jsonb NOT NULL DEFAULT '{}';
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE core.companies DROP custom_fields;
            ALTER TABLE core.branches DROP custom_fields;
            ALTER TABLE core.departments DROP custom_fields;
            DROP TABLE core.form_submission_files, core.form_submissions, core.forms;
            SQL);
    }
};
