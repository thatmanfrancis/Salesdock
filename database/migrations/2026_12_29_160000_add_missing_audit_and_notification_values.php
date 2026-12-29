<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The app writes these values, but the original Postgres types never had them,
 * so saving one failed with "invalid input value for enum".
 */
return new class extends Migration
{
    /**
     * Postgres cannot use a new enum value inside the transaction that adds it.
     */
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TYPE "AuditAction" ADD VALUE IF NOT EXISTS \'PAYMENT_RECONCILIATION_REQUIRED\'');
        DB::statement('ALTER TYPE "AuditAction" ADD VALUE IF NOT EXISTS \'FEZ_WEBHOOK_REGISTERED\'');
        DB::statement('ALTER TYPE "NotificationType" ADD VALUE IF NOT EXISTS \'DELIVERY_ATTENTION\'');
    }

    /**
     * Postgres cannot remove a value from a type, and an unused value does no harm.
     */
    public function down(): void
    {
        //
    }
};
