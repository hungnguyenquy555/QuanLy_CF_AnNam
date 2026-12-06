<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * C04.10 — periodic stocktake schedules (contract request C04 §1, chief 2026-12-06).
 * A schedule opens one stocktake per warehouse per due date; stocktakes keep their scheduled date and scope.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stocktake_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id')->constrained('warehouses');
            $table->string('frequency', 10);
            $table->unsignedTinyInteger('day_of_period')->default(1);
            $table->string('category', 60)->nullable();
            $table->boolean('active')->default(true);
            $table->date('last_opened_for')->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();
            $table->index(['active', 'frequency']);
        });

        Schema::table('stocktakes', function (Blueprint $table) {
            $table->date('scheduled_for')->nullable()->after('reason');
            $table->json('scope')->nullable()->after('scheduled_for');
            $table->foreignId('stocktake_schedule_id')->nullable()->after('scope')->constrained('stocktake_schedules')->nullOnDelete();
            $table->unique(['stocktake_schedule_id', 'scheduled_for']);
        });
    }

    public function down(): void
    {
        Schema::table('stocktakes', function (Blueprint $table) {
            $table->dropUnique(['stocktake_schedule_id', 'scheduled_for']);
            $table->dropConstrainedForeignId('stocktake_schedule_id');
            $table->dropColumn(['scheduled_for', 'scope']);
        });
        Schema::dropIfExists('stocktake_schedules');
    }
};
