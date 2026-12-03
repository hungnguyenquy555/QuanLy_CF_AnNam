<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureOwnerTwoFactor
{
    /**
     * Send an owner without two-factor sign-in to the setup page when the shop requires it.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (config('cafe.require_owner_2fa') && $user?->role === 'owner' && $user->two_factor_confirmed_at === null) {
            return redirect()->route('account.two-factor')->with('warning', 'Tài khoản chủ quán cần bật xác thực 2 lớp trước khi tiếp tục.');
        }

        return $next($request);
    }
}
