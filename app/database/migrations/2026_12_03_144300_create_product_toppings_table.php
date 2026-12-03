<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_toppings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->unsignedBigInteger('price');
            $table->boolean('available')->default(true);
            $table->timestamps();
            $table->unique(['product_id', 'name']);
        });
        Schema::table('order_items', function (Blueprint $table) {
            $table->json('topping_ids')->nullable();
            $table->json('toppings_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn(['topping_ids', 'toppings_snapshot']);
        });
        Schema::dropIfExists('product_toppings');
    }
};
