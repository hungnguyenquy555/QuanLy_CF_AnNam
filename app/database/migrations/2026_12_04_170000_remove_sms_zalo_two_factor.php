<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sign-in codes by SMS / Zalo were dropped in favour of free email codes: remove the stored phone numbers and tokens.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'two_factor_phone')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn(['two_factor_phone', 'two_factor_phone_verified_at']);
            });
        }
        if (Schema::hasTable('settings')) {
            DB::table('settings')->whereIn('key', ['zalo_access_token', 'zalo_access_expires', 'zalo_refresh_token'])->delete();
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('two_factor_phone', 20)->nullable();
            $table->timestamp('two_factor_phone_verified_at')->nullable();
        });
    }
};
