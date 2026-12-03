<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ingredients', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('unit', 20);
            $table->bigInteger('stock_milli')->default(0);
            $table->unsignedBigInteger('low_stock_milli')->default(0);
            $table->timestamps();
        });
        Schema::create('product_recipes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('quantity_milli');
            $table->timestamps();
            $table->unique(['product_id', 'ingredient_id']);
        });
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ingredient_id')->constrained();
            $table->foreignId('user_id')->nullable()->constrained('users');
            $table->foreignId('order_batch_id')->nullable()->constrained();
            $table->bigInteger('change_milli');
            $table->string('reason', 200);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('product_recipes');
        Schema::dropIfExists('ingredients');
    }
};
