<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SalesDock's own account belongs to no shop, and shops using it have no login of their own.
        Schema::table('delivery_accounts', function (Blueprint $table): void {
            $table->string('tenantId')->nullable()->change();
            $table->text('userId')->nullable()->change();
            $table->text('password')->nullable()->change();
        });

        Schema::table('deliveries', function (Blueprint $table): void {
            $table->string('billedTo')->default('SHOP');
            $table->decimal('feeCollected', 12, 2)->nullable();
            $table->timestamp('feeCollectedAt')->nullable();
            $table->index(['billedTo', 'createdAt']);
        });

        Schema::create('delivery_charges', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('tenantId')->index();
            $table->string('deliveryId')->nullable()->index();
            $table->string('orderId')->nullable();
            $table->string('kind');
            $table->decimal('amount', 12, 2);
            $table->text('reason')->nullable();
            $table->string('reference')->nullable()->unique();
            $table->string('createdBy')->nullable();
            $table->timestamp('createdAt')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_charges');
        Schema::table('deliveries', function (Blueprint $table): void {
            $table->dropIndex(['billedTo', 'createdAt']);
            $table->dropColumn(['billedTo', 'feeCollected', 'feeCollectedAt']);
        });
        // The login columns stay nullable, because rows saved without a login could not be converted back.
    }
};
