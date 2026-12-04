<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\StaffRoles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DemoLoginController extends Controller
{
    /**
     * Sign in as the test account of a role in one click. Only available while CAFE_DEMO_LOGIN is on outside
     * production; the test accounts get a random password nobody knows, so they cannot be used any other way.
     */
    public function store(Request $request, string $role): RedirectResponse
    {
        abort_unless(StaffRoles::demoLoginEnabled() && isset(StaffRoles::DEMO_ACCOUNTS[$role]), 404);
        $account = StaffRoles::DEMO_ACCOUNTS[$role];
        $user = User::query()->where('email', $account['email'])->first();
        if (($account['existing'] ?? false) && ! $user) {
            return redirect()->route('login')->withErrors(['email' => 'Hãy đăng nhập '.$account['email'].' bằng email và mật khẩu.']);
        }
        $user ??= User::query()->forceCreate([
            'name' => $account['name'],
            'email' => $account['email'],
            'password' => Hash::make(Str::random(48)),
            'role' => $role,
            'active' => true,
        ]);
        if (! $user->active || $user->role !== $role) {
            return redirect()->route('login')->withErrors(['email' => 'Tài khoản thử "'.$account['name'].'" đã bị khóa hoặc đổi vai trò.']);
        }
        if ($user->two_factor_confirmed_at !== null) {
            $request->session()->forget(['two_factor.email_code', 'two_factor.email_sent_at']);
            $request->session()->put('two_factor.pending', ['id' => $user->id, 'expires' => now()->addMinutes(TwoFactorController::CHALLENGE_MINUTES)->timestamp]);

            return redirect()->route('two-factor.challenge');
        }

        Auth::login($user);
        $request->session()->regenerate();
        $this->audit('auth.login', 'user', $user->id, ['demo' => true, 'ip' => $request->ip()]);

        return redirect(StaffRoles::home($role));
    }
}
