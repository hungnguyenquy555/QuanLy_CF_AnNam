<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cafe_tables', function (Blueprint $table) {
            $table->timestamp('deleted_at')->nullable()->index();
            $table->string('live_name', 40)->nullable()->unique();
        });
        DB::table('cafe_tables')->update(['live_name' => DB::raw('name')]);
        Schema::table('cafe_tables', function (Blueprint $table) {
            $table->dropUnique('cafe_tables_name_unique');
        });
    }

    public function down(): void
    {
        Schema::table('cafe_tables', function (Blueprint $table) {
            $table->unique('name');
            $table->dropUnique('cafe_tables_live_name_unique');
            $table->dropColumn(['live_name', 'deleted_at']);
        });
    }
};
