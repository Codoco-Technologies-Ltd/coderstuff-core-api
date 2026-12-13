<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// A migration that is always newer than the real ones, to stand for the next release's.
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('CREATE TABLE core.marker (id int)');
    }
};
