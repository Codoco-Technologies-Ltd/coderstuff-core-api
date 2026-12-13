<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Legal companies, their offices and their departments. A department spans its company's offices.
        DB::unprepared(<<<'SQL'
            CREATE TABLE core.companies (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                name varchar(200) NOT NULL,
                legal_name varchar(200),
                tax_id varchar(50),
                country_code char(2) NOT NULL CHECK (country_code ~ '^[A-Z]{2}$'),
                currency_code char(3) NOT NULL CHECK (currency_code ~ '^[A-Z]{3}$'),
                is_active boolean NOT NULL DEFAULT true,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE UNIQUE INDEX companies_name ON core.companies (lower(name));

            CREATE TABLE core.branches (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                company_id uuid NOT NULL REFERENCES core.companies,
                name varchar(200) NOT NULL,
                address varchar(500),
                timezone varchar(64) NOT NULL,
                is_active boolean NOT NULL DEFAULT true,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE UNIQUE INDEX branches_name ON core.branches (company_id, lower(name));

            CREATE TABLE core.departments (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                company_id uuid NOT NULL REFERENCES core.companies,
                parent_id uuid,
                name varchar(200) NOT NULL,
                is_active boolean NOT NULL DEFAULT true,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (id, company_id),
                -- A department sits under one of the same company only.
                FOREIGN KEY (parent_id, company_id) REFERENCES core.departments (id, company_id),
                CHECK (parent_id <> id)
            );
            CREATE UNIQUE INDEX departments_name ON core.departments (company_id, lower(name));
            CREATE INDEX departments_parent ON core.departments (parent_id);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE core.departments, core.branches, core.companies;');
    }
};
