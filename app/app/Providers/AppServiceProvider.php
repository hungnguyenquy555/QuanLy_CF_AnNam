<?php

namespace App\Providers;

use App\Support\ShopSettings;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Paginator::useBootstrapFive();
        // The interface is Vietnamese: relative times read "29 phút trước", not "29 minutes ago".
        Carbon::setLocale('vi');
        CarbonImmutable::setLocale('vi');
        $this->configureRateLimiting();
        View::composer('*', function ($view): void {
            $view->with('shop', ShopSettings::all());
        });
    }

    /**
     * Define rate limits that tolerate a whole cafe sharing one public IP.
     *
     * QR orders are limited per table, with only a generous per-IP ceiling, so guests
     * on the cafe Wi-Fi (one NAT address) do not block each other. Logins are limited
     * per email and IP, so one mistyped password does not lock out the other staff.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('qr-order', function (Request $request): array {
            return [
                Limit::perMinute(10)->by('qr-order:table:'.$request->route('token')),
                Limit::perMinute(120)->by('qr-order:ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('qr-request', function (Request $request): array {
            return [
                Limit::perMinute(6)->by('qr-request:table:'.$request->route('token')),
                Limit::perMinute(60)->by('qr-request:ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('login', function (Request $request): array {
            return [
                Limit::perMinute(5)->by('login:'.Str::lower((string) $request->input('email')).'|'.$request->ip()),
                Limit::perMinute(60)->by('login:ip:'.$request->ip()),
            ];
        });
        RateLimiter::for('demo-login', fn (Request $request): Limit => Limit::perMinute(30)->by('demo-login:'.$request->ip()));
    }
}
