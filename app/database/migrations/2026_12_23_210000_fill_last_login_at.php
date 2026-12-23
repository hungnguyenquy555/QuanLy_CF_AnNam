<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Sign-ins were only written to the history until now: copy each account's latest one to users.last_login_at.
     */
    public function up(): void
    {
        DB::table('users')->whereNull('last_login_at')->update(['last_login_at' => DB::raw(
            "(select max(audit_logs.created_at) from audit_logs where audit_logs.action = 'auth.login' and audit_logs.subject_type = 'user' and audit_logs.subject_id = users.id)"
        )]);
    }

    /**
     * Nothing to undo: the copied dates stay correct.
     */
    public function down(): void {}
};
