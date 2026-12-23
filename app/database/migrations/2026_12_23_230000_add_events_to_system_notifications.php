<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What a notification is about (F03): its kind, the one thing it tells about, the items it lists, and when that
     * thing was dealt with. Each person hears about one thing once, so the key is unique per person while it is open;
     * messages people send each other have no key.
     */
    public function up(): void
    {
        Schema::table('system_notifications', function (Blueprint $table): void {
            $table->string('event', 40)->nullable()->after('user_id');
            $table->string('event_key', 120)->nullable()->after('event');
            $table->json('subjects')->nullable()->after('link');
            $table->timestamp('resolved_at')->nullable()->after('read_at');
            $table->unique(['user_id', 'event_key']);
            $table->index(['event', 'resolved_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('system_notifications', function (Blueprint $table): void {
            $table->dropIndex(['event', 'resolved_at']);
            $table->dropUnique(['user_id', 'event_key']);
            $table->dropColumn(['event', 'event_key', 'subjects', 'resolved_at']);
        });
    }
};
