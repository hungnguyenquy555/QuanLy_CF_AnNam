<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces HTTPS when the shop enables CAFE_FORCE_HTTPS (typically behind a public domain).
 * Local LAN HTTP stays untouched while the flag is false.
 */
class EnsureHttps
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (config('cafe.force_https') && ! $request->isSecure()) {
            if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
                return redirect()->secure($request->getRequestUri(), 301);
            }

            abort(403, 'Vui lòng truy cập qua kết nối bảo mật HTTPS.');
        }

        return $next($request);
    }
}
