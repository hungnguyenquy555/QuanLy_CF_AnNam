<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add table capacity and guest requests for staff or the bill.
     */
    public function up(): void
    {
        Schema::table('cafe_tables', function (Blueprint $table) {
            $table->unsignedSmallInteger('capacity')->nullable()->after('area');
        });
        Schema::create('service_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cafe_table_id')->constrained('cafe_tables');
            $table->foreignId('table_session_id')->nullable()->constrained();
            $table->string('type', 20);
            $table->string('status', 20)->default('open');
            $table->foreignId('handled_by')->nullable()->constrained('users');
            $table->timestamp('handled_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'cafe_table_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('service_requests');
        Schema::table('cafe_tables', function (Blueprint $table) {
            $table->dropColumn('capacity');
        });
    }
};
