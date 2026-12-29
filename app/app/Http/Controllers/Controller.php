<?php

namespace App\Http\Controllers;

use App\Domains\System\Services\F01_Auth\DeviceAgentParser;
use App\Support\StaffRoles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

abstract class Controller
{
    protected function permission(string $permission): void
    {
        $user = Auth::user();
        abort_unless($user && (StaffRoles::allowed($user->role, $permission)), 403, 'Tài khoản không có quyền thao tác này.');
    }

    /**
     * Stop the request unless the signed-in user holds one of the allowed roles.
     *
     * @param  array<int, string>  $allowed
     */
    protected function role(array $allowed): void
    {
        abort_unless(Auth::check() && in_array(Auth::user()->role, $allowed, true), 403);
    }

    /**
     * Put the typed email in lower case, the way accounts are stored, before it is checked or looked up: SQLite tells
     * "An@" from "an@", MySQL does not.
     */
    protected function lowercaseEmail(Request $request): void
    {
        $email = $request->input('email');
        if (is_string($email)) {
            $request->merge(['email' => Str::lower(trim($email))]);
        }
    }

    /**
     * Append an entry to the audit log for the signed-in user.
     *
     * @param  array<string, mixed>  $details
     */
    protected function audit(string $action, string $type, int $id, array $details = []): void
    {
        DB::table('audit_logs')->insert([
            // Always the staff member (web guard), never a website customer signed in on the same browser.
            'user_id' => Auth::guard('web')->id(), 'action' => $action, 'subject_type' => $type,
            'subject_id' => $id, 'details' => json_encode($details, JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Record a sign-in related event about a user account, before anyone is signed in.
     *
     * @param  array<string, mixed>  $details
     */
    protected function auditFor(?int $actorId, string $action, int $subjectUserId, array $details = []): void
    {
        DB::table('audit_logs')->insert([
            'user_id' => $actorId, 'action' => $action, 'subject_type' => 'user',
            'subject_id' => $subjectUserId, 'details' => json_encode($details, JSON_UNESCAPED_UNICODE),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Note a successful staff sign-in, shown in the sign-in history and as the account's last sign-in.
     *
     * @param  array<string, mixed>  $details
     */
    protected function recordSignIn(Request $request, int $userId, array $details = []): void
    {
        DB::table('users')->where('id', $userId)->update(['last_login_at' => now(), 'failed_login_count' => 0, 'locked_until' => null]);
        $this->audit('auth.login', 'user', $userId, $details + $this->signInSource($request));
    }

    /**
     * Where a sign-in attempt came from.
     *
     * @return array{ip: ?string, device: string}
     */
    protected function signInSource(Request $request): array
    {
        return ['ip' => $request->ip(), 'device' => DeviceAgentParser::parse($request->userAgent())['device_label']];
    }

    /**
     * Fields whose value differs between a stored row and the new values, as {field: {from, to}}.
     *
     * @param  array<string, mixed>  $after
     * @return array<string, array{from: mixed, to: mixed}>
     */
    protected function changes(object $before, array $after): array
    {
        $changes = [];
        foreach ($after as $field => $value) {
            $old = $before->{$field} ?? null;
            if ((string) $old !== (string) $value) {
                $changes[$field] = ['from' => $old, 'to' => $value];
            }
        }

        return $changes;
    }
}
