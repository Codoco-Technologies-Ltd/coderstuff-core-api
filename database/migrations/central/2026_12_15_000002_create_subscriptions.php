<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- Per cycle and currency. Money is fixed-precision decimal; the ceiling keeps proration inside 64-bit integers.
            CREATE TABLE plan_prices (
                plan_id uuid NOT NULL REFERENCES plans,
                cycle varchar(7) NOT NULL CHECK (cycle IN ('monthly','yearly')),
                currency char(3) NOT NULL CHECK (currency ~ '^[A-Z]{3}$'),
                amount numeric(12,2) NOT NULL CHECK (amount BETWEEN 0 AND 10000000),
                PRIMARY KEY (plan_id, cycle, currency)
            );

            -- One per company. `price` is what the current period was charged in full, so a change can credit the rest.
            CREATE TABLE subscriptions (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                tenant_id uuid NOT NULL UNIQUE REFERENCES tenants,
                plan_id uuid NOT NULL REFERENCES plans,
                pending_plan_id uuid REFERENCES plans,
                cycle varchar(7) NOT NULL CHECK (cycle IN ('monthly','yearly')),
                currency char(3) NOT NULL CHECK (currency ~ '^[A-Z]{3}$'),
                price numeric(12,2) NOT NULL CHECK (price BETWEEN 0 AND 10000000),
                period_start timestamptz NOT NULL,
                period_end timestamptz NOT NULL,
                cancel_at_period_end boolean NOT NULL DEFAULT false,
                ended_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CHECK (period_end > period_start)
            );

            CREATE SEQUENCE IF NOT EXISTS invoice_numbers;

            CREATE TABLE invoices (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                number varchar(20) NOT NULL UNIQUE DEFAULT 'INV-' || lpad(nextval('invoice_numbers')::text, 6, '0'),
                tenant_id uuid NOT NULL REFERENCES tenants,
                subscription_id uuid NOT NULL REFERENCES subscriptions,
                kind varchar(12) NOT NULL CHECK (kind IN ('subscription','proration')),
                currency char(3) NOT NULL CHECK (currency ~ '^[A-Z]{3}$'),
                total numeric(12,2) NOT NULL CHECK (total >= 0),
                status varchar(5) NOT NULL DEFAULT 'open' CHECK (status IN ('open','paid','void')),
                period_start timestamptz NOT NULL,
                period_end timestamptz NOT NULL,
                issued_at timestamptz NOT NULL DEFAULT now(),
                due_at timestamptz NOT NULL,
                paid_at timestamptz,
                voided_at timestamptz,
                CHECK ((status = 'paid') = (paid_at IS NOT NULL)),
                CHECK ((status = 'void') = (voided_at IS NOT NULL))
            );
            -- Issuing the next period's invoice twice is impossible, not just unlikely.
            CREATE UNIQUE INDEX invoices_one_per_period ON invoices (subscription_id, period_start) WHERE kind = 'subscription';
            CREATE INDEX invoices_tenant_status ON invoices (tenant_id, status);

            CREATE TABLE invoice_lines (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                invoice_id uuid NOT NULL REFERENCES invoices,
                kind varchar(17) NOT NULL CHECK (kind IN ('plan','proration_credit','proration_charge')),
                description varchar(200) NOT NULL,
                amount numeric(12,2) NOT NULL
            );
            CREATE INDEX invoice_lines_invoice ON invoice_lines (invoice_id);

            -- Financial records are append-only: once issued only the status may move, and only out of 'open'.
            CREATE TRIGGER invoice_lines_append_only BEFORE UPDATE OR DELETE OR TRUNCATE
                ON invoice_lines FOR EACH STATEMENT EXECUTE FUNCTION reject_change();
            CREATE TRIGGER invoices_no_delete BEFORE DELETE OR TRUNCATE
                ON invoices FOR EACH STATEMENT EXECUTE FUNCTION reject_change();

            CREATE OR REPLACE FUNCTION invoices_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.status <> 'open'
                    OR (to_jsonb(NEW) - 'status' - 'paid_at' - 'voided_at') IS DISTINCT FROM (to_jsonb(OLD) - 'status' - 'paid_at' - 'voided_at') THEN
                    RAISE EXCEPTION 'invoice % is closed or its figures cannot change', OLD.number USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER invoices_guard BEFORE UPDATE ON invoices FOR EACH ROW EXECUTE FUNCTION invoices_guard();

            -- The lines add up to the total, checked when the transaction ends.
            CREATE OR REPLACE FUNCTION invoices_total_matches() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.total <> (SELECT coalesce(sum(amount), 0) FROM invoice_lines WHERE invoice_id = NEW.id) THEN
                    RAISE EXCEPTION 'invoice % does not add up', NEW.number USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END $$;
            CREATE CONSTRAINT TRIGGER invoices_total_matches AFTER INSERT ON invoices
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION invoices_total_matches();

            -- One reminder step per invoice, kept so it is never sent twice.
            CREATE TABLE dunning_notices (
                invoice_id uuid NOT NULL REFERENCES invoices,
                step smallint NOT NULL CHECK (step >= 0),
                sent_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (invoice_id, step)
            );
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE dunning_notices, invoice_lines, invoices, subscriptions, plan_prices;
            DROP SEQUENCE invoice_numbers;
            DROP FUNCTION invoices_total_matches();
            DROP FUNCTION invoices_guard();
            SQL);
    }
};
