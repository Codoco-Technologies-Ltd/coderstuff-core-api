<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE accounts (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                name varchar(200) NOT NULL,
                email varchar(254),
                email_verified_at timestamptz,
                phone varchar(16) CHECK (phone ~ '^\+[1-9][0-9]{6,14}$'),
                phone_verified_at timestamptz,
                password_hash varchar(255),
                managed_by_tenant_id uuid REFERENCES tenants,
                must_change_password boolean NOT NULL DEFAULT false,
                locked_until timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT accounts_verified_email CHECK (email_verified_at IS NULL OR email IS NOT NULL),
                CONSTRAINT accounts_verified_phone CHECK (phone_verified_at IS NULL OR phone IS NOT NULL),
                -- The ownership rule: once a person verifies an address, no company manages the account.
                CONSTRAINT accounts_managed_is_unverified CHECK
                    (managed_by_tenant_id IS NULL OR (email_verified_at IS NULL AND phone_verified_at IS NULL))
            );
            -- Unverified addresses may repeat: typing one in must not claim it.
            CREATE UNIQUE INDEX accounts_verified_email_unique ON accounts (lower(email)) WHERE email_verified_at IS NOT NULL;
            CREATE UNIQUE INDEX accounts_verified_phone_unique ON accounts (phone) WHERE phone_verified_at IS NOT NULL;

            CREATE TABLE memberships (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                tenant_id uuid NOT NULL REFERENCES tenants,
                account_id uuid NOT NULL REFERENCES accounts,
                login_email varchar(254) CHECK (login_email LIKE '%@%'),
                login_phone varchar(16) CHECK (login_phone ~ '^\+[1-9][0-9]{6,14}$'),
                -- Must not look like an email or a phone number, so an identifier matches one person.
                employee_code varchar(64) CHECK (employee_code = btrim(employee_code) AND employee_code !~ '@|^\+|^01[3-9][0-9]{8}$'),
                status varchar(10) NOT NULL DEFAULT 'invited' CHECK (status IN ('invited','active','suspended','removed')),
                is_owner boolean NOT NULL DEFAULT false,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (tenant_id, account_id)
            );
            CREATE INDEX memberships_account ON memberships (account_id);
            CREATE UNIQUE INDEX memberships_email_unique ON memberships (tenant_id, lower(login_email));
            CREATE UNIQUE INDEX memberships_phone_unique ON memberships (tenant_id, login_phone);
            CREATE UNIQUE INDEX memberships_code_unique ON memberships (tenant_id, lower(employee_code));

            -- A managed account belongs only to the company that manages it.
            CREATE OR REPLACE FUNCTION check_managed_membership() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF EXISTS (SELECT 1 FROM accounts WHERE id = NEW.account_id
                           AND managed_by_tenant_id <> NEW.tenant_id) THEN
                    RAISE EXCEPTION 'account is managed by another company' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER memberships_managed BEFORE INSERT OR UPDATE OF tenant_id, account_id
                ON memberships FOR EACH ROW EXECUTE FUNCTION check_managed_membership();

            -- Management is set when the account is created, never later: no company can claim an existing one.
            CREATE OR REPLACE FUNCTION reject_account_claim() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'an existing account cannot become managed' USING ERRCODE = 'check_violation';
            END $$;
            CREATE TRIGGER accounts_no_claim BEFORE UPDATE OF managed_by_tenant_id ON accounts FOR EACH ROW
                WHEN (NEW.managed_by_tenant_id IS NOT NULL AND NEW.managed_by_tenant_id IS DISTINCT FROM OLD.managed_by_tenant_id)
                EXECUTE FUNCTION reject_account_claim();

            CREATE TABLE landlord_users (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                name varchar(200) NOT NULL,
                email varchar(254) NOT NULL,
                password_hash varchar(255) NOT NULL,
                status varchar(10) NOT NULL DEFAULT 'active' CHECK (status IN ('active','disabled')),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE UNIQUE INDEX landlord_users_email_unique ON landlord_users (lower(email));
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE landlord_users, memberships, accounts; DROP FUNCTION check_managed_membership(), reject_account_claim();');
    }
};
