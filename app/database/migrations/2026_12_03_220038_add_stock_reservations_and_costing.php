<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Reserve stock at confirmation and consume it when preparation starts; track purchase units,
     * moving-average cost, size-specific recipes and topping recipes.
     */
    public function up(): void
    {
        Schema::table('ingredients', function (Blueprint $table) {
            $table->bigInteger('reserved_milli')->default(0)->after('stock_milli');
            $table->decimal('avg_cost', 14, 4)->default(0)->after('low_stock_milli');
            $table->string('purchase_unit', 20)->nullable()->after('avg_cost');
            $table->decimal('purchase_factor', 14, 3)->nullable()->after('purchase_unit');
        });

        Schema::table('product_recipes', function (Blueprint $table) {
            $table->foreignId('product_size_id')->nullable()->after('product_id')->constrained('product_sizes')->cascadeOnDelete();
            $table->unique(['product_id', 'product_size_id', 'ingredient_id'], 'product_recipes_line_unique');
        });
        Schema::table('product_recipes', function (Blueprint $table) {
            $table->dropUnique(['product_id', 'ingredient_id']);
        });

        Schema::create('topping_recipes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_topping_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('quantity_milli');
            $table->timestamps();
            $table->unique(['product_topping_id', 'ingredient_id']);
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->string('type', 20)->default('adjustment')->after('order_batch_id');
            $table->foreignId('order_item_id')->nullable()->after('order_batch_id')->constrained();
            $table->decimal('unit_cost', 14, 4)->nullable()->after('change_milli');
            $table->index(['type', 'created_at']);
        });
        DB::table('stock_movements')->whereNotNull('order_batch_id')->update(['type' => 'consume']);

        Schema::create('stock_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained();
            $table->unsignedBigInteger('quantity_milli');
            $table->string('status', 20)->default('reserved');
            $table->timestamps();
            $table->index(['order_item_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('stock_reservations');
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropIndex(['type', 'created_at']);
            $table->dropConstrainedForeignId('order_item_id');
            $table->dropColumn(['type', 'unit_cost']);
        });
        Schema::dropIfExists('topping_recipes');
        Schema::table('product_recipes', function (Blueprint $table) {
            $table->unique(['product_id', 'ingredient_id']);
        });
        Schema::table('product_recipes', function (Blueprint $table) {
            $table->dropUnique('product_recipes_line_unique');
            $table->dropConstrainedForeignId('product_size_id');
        });
        Schema::table('ingredients', function (Blueprint $table) {
            $table->dropColumn(['reserved_milli', 'avg_cost', 'purchase_unit', 'purchase_factor']);
        });
    }
};
