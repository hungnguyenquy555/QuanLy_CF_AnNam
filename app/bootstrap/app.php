<?php

use App\Http\Middleware\EnsureUserIsActive;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [EnsureUserIsActive::class]);
        // Website customers sign in on their own page; staff keep the staff sign-in.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('tai-khoan*') ? route('customer.login') : route('login'));
        $middleware->redirectUsersTo(fn (Request $request) => $request->is('tai-khoan*') ? route('customer.account') : '/staff');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->render(function (HttpExceptionInterface $exception, Request $request) {
            $blockedStatuses = [
                409 => 'Thao tác không thực hiện được vì dữ liệu vừa thay đổi. Hãy kiểm tra lại.',
                419 => 'Phiên làm việc đã hết hạn. Hãy thử lại.',
                422 => 'Dữ liệu gửi lên chưa hợp lệ. Hãy kiểm tra lại.',
                429 => 'Bạn thao tác quá nhanh. Hãy chờ một chút rồi thử lại.',
            ];
            $status = $exception->getStatusCode();
            if ($request->isMethod('GET') || $request->expectsJson() || ! isset($blockedStatuses[$status])) {
                return null;
            }

            return redirect()->back()
                ->withInput($request->except(['password', 'password_confirmation', 'current_password', '_token']))
                // The rate limiter's own message is English ("Too Many Attempts."): show ours instead.
                ->withErrors(['action' => $exception instanceof ThrottleRequestsException
                    ? $blockedStatuses[429]
                    : ($exception->getMessage() ?: $blockedStatuses[$status])]);
        });
    })->create();
