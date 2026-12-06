<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsActive
{
    /**
     * Sign out a staff member whose account the owner has locked since they logged in. Only the staff ("web") guard
     * is checked: on website account pages the default guard is the customer one.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('web');
        $user = $guard->user();
        if ($user !== null && ! $user->active) {
            $guard->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect('/login')->withErrors(['email' => 'Tài khoản đã bị khóa. Hãy liên hệ chủ quán.']);
        }

        return $next($request);
    }
}
