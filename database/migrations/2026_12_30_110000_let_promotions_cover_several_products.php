<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotion_products', function (Blueprint $table) {
            $table->string('promotionId');
            $table->string('productId');
            $table->primary(['promotionId', 'productId']);
            $table->index(['productId']);
            $table->foreign('promotionId')->references('id')->on('promotions')->cascadeOnDelete();
            $table->foreign('productId')->references('id')->on('products')->cascadeOnDelete();
        });

        // Explicit, so a promotion that loses its last product never turns into a store-wide one.
        Schema::table('promotions', function (Blueprint $table) {
            $table->boolean('coversAllProducts')->default(DB::raw('false'));
        });

        DB::table('promotions')->whereNull('productId')->update(['coversAllProducts' => DB::raw('true')]);
        DB::table('promotions')->whereNotNull('productId')->orderBy('id')->each(function (object $promotion): void {
            $attached = DB::table('products')->where('activePromoId', $promotion->id)->where('tenantId', $promotion->tenantId)->pluck('id');
            DB::table('promotion_products')->insert($attached->push($promotion->productId)->unique()->values()
                ->map(fn (string $productId): array => ['promotionId' => $promotion->id, 'productId' => $productId])->all());
        });

        // Days were saved as UTC days, so every promotion started and ended an hour late in Nigeria.
        DB::table('promotions')->orderBy('id')->each(function (object $promotion): void {
            $start = Carbon::parse($promotion->startDatetime, 'UTC');
            $end = Carbon::parse($promotion->endDatetime, 'UTC');
            DB::table('promotions')->where('id', $promotion->id)->update([
                'startDatetime' => $start->format('H:i:s') === '00:00:00' ? $start->subHour() : $start,
                'endDatetime' => $end->format('H:i:s') === '23:59:59' ? $end->subHour() : $end,
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('promotions', function (Blueprint $table) {
            $table->dropColumn('coversAllProducts');
        });
        Schema::dropIfExists('promotion_products');
    }
};
