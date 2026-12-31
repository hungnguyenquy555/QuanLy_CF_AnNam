<?php

use App\Http\Middleware\EnsureHttps;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $proxies = trim((string) env('TRUSTED_PROXIES', ''));
        if ($proxies !== '') {
            $middleware->trustProxies(at: $proxies === '*' ? '*' : array_values(array_filter(array_map('trim', explode(',', $proxies)))));
        }
        $middleware->validateCsrfTokens(except: ['api/webhooks/bank-transfer']);
        $middleware->append(EnsureHttps::class);
        $middleware->append(SecurityHeaders::class);
        $middleware->web(append: [EnsureUserIsActive::class]);
        // Passwords are checked exactly as typed, like on the sign-in form.
        $middleware->trimStrings(except: ['mailbox_current_password']);
        // Website customers sign in on their own page; staff keep the staff sign-in.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('tai-khoan*') ? route('customer.login') : route('login'));
        $middleware->redirectUsersTo(fn (Request $request) => $request->is('tai-khoan*') ? route('customer.account') : '/staff');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Secrets typed into a form are never copied into the session when validation fails.
        $exceptions->dontFlash(['mail_app_password', 'mailbox_current_password']);
        // A scheduled command that keeps failing runs again every minute. Its own warning has the reason and hen-gio.log
        // has a line per run, so one stack trace a day is enough.
        $exceptions->throttle(fn (Throwable $exception): ?Limit => str_starts_with($exception->getMessage(), 'Scheduled command [')
            ? Limit::perDay(1)->by('scheduled-command:'.$exception->getMessage())
            : null);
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

// The demo shop (App\Support\CleanDemo) names its own folder here, so it never reads the .env of the shop on this computer
// and never writes among its uploads and logs. The second line is needed because Laravel looks for LARAVEL_STORAGE_PATH only
// in $_ENV and $_SERVER, and PHP's own web server puts it in neither.
if (is_string($folder = getenv('CAFE_ENV_PATH')) && $folder !== '') {
    $app->useEnvironmentPath($folder);
    $app->useStoragePath($folder.'/kho');
}

return $app;
