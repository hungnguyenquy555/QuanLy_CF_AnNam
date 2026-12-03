<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A table pushed together with another table joins that table's open session,
     * so QR orders from either table land on one bill.
     */
    public function up(): void
    {
        Schema::table('cafe_tables', function (Blueprint $table) {
            $table->foreignId('joined_session_id')->nullable()->after('area_id')->constrained('table_sessions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('cafe_tables', function (Blueprint $table) {
            $table->dropConstrainedForeignId('joined_session_id');
        });
    }
};
