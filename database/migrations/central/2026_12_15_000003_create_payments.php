<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- One try to pay an invoice. `id` is what the gateway calls our reference. `receipt` is the gateway's own number for
            -- the money, kept for reconciliation; unique per gateway, so one transaction can never pay two payments.
            CREATE TABLE payments (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                invoice_id uuid NOT NULL REFERENCES invoices,
                gateway varchar(20) NOT NULL CHECK (gateway IN ('sslcommerz','bkash')),
                amount numeric(12,2) NOT NULL CHECK (amount > 0),
                currency char(3) NOT NULL CHECK (currency ~ '^[A-Z]{3}$'),
                status varchar(10) NOT NULL DEFAULT 'initiated' CHECK (status IN ('initiated','failed','applied','unapplied')),
                gateway_ref text,
                receipt text,
                created_at timestamptz NOT NULL DEFAULT now(),
                paid_at timestamptz,
                CHECK ((status IN ('applied','unapplied')) = (paid_at IS NOT NULL AND receipt IS NOT NULL))
            );
            CREATE INDEX payments_invoice ON payments (invoice_id);
            CREATE UNIQUE INDEX payments_gateway_ref ON payments (gateway, gateway_ref) WHERE gateway_ref IS NOT NULL;
            CREATE UNIQUE INDEX payments_receipt ON payments (gateway, receipt) WHERE receipt IS NOT NULL;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE payments');
    }
};
