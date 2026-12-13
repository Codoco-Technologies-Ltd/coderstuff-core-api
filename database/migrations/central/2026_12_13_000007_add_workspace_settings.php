<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // ISO days (7 is Sunday). The defaults are Bangladesh, the first market.
        DB::unprepared(<<<'SQL'
            ALTER TABLE tenants
                ADD week_start smallint NOT NULL DEFAULT 7 CHECK (week_start BETWEEN 1 AND 7),
                ADD fiscal_year_start_month smallint NOT NULL DEFAULT 7 CHECK (fiscal_year_start_month BETWEEN 1 AND 12);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('ALTER TABLE tenants DROP week_start, DROP fiscal_year_start_month;');
    }
};
