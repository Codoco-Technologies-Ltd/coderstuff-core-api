<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // An ordinary trigger is skipped by a session in replication mode; this one never is.
        DB::unprepared('ALTER TABLE core.audit_log ENABLE ALWAYS TRIGGER audit_log_append_only;');
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE core.audit_log ENABLE TRIGGER audit_log_append_only;');
    }
};
