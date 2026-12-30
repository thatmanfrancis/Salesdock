<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['expenses', 'staff_payroll', 'purchase_orders', 'notifications', 'storefront_config'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->string('branchId')->nullable()->index();
            });
        }
        Schema::table('branches', function (Blueprint $table): void {
            $table->string('state')->nullable();
        });
        if (Schema::hasTable('branch_stocks')) {
            Schema::table('branch_stocks', function (Blueprint $table): void {
                $table->timestamp('restockDraftedAt')->nullable();
            });
        }

        DB::statement('update staff_payroll set "branchId" = (select u."branchId" from users u where u.id = staff_payroll."userId")');
    }

    public function down(): void
    {
        if (Schema::hasColumn('branch_stocks', 'restockDraftedAt')) {
            Schema::table('branch_stocks', fn (Blueprint $table) => $table->dropColumn('restockDraftedAt'));
        }
        Schema::table('branches', fn (Blueprint $table) => $table->dropColumn('state'));
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropIndex(['branchId']);
                $table->dropColumn('branchId');
            });
        }
    }
};
