<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('cafe_tables', function (Blueprint $table) {
            $table->boolean('is_demo')->default(false)->index();
        });
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('is_demo')->default(false)->index();
        });
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('is_demo'));
        Schema::table('cafe_tables', fn (Blueprint $table) => $table->dropColumn('is_demo'));
    }
};
