<?php

namespace App\Providers;

use App\Domains\System\Services\F03_Notification\NotificationInbox;
use App\Support\ShopMailbox;
use App\Support\ShopSettings;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\View\View as ViewInstance;
use Symfony\Component\HttpFoundation\Response;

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
        if (config('cafe.force_https')) {
            URL::forceScheme('https');
        }
        Paginator::useBootstrapFive();
        // The interface is Vietnamese: relative times read "29 phút trước", not "29 minutes ago".
        Carbon::setLocale('vi');
        CarbonImmutable::setLocale('vi');
        $this->configureRateLimiting();
        // The owner can set the shop's sending Gmail on the settings page instead of editing the server's .env file.
        ShopMailbox::apply();
        View::composer('*', fn (ViewInstance $view) => $view->with('shop', ShopSettings::all()));
        // The bell of the staff pages shows its number at once; public/cafe-notify.js keeps it current afterwards.
        View::composer('layouts.metis', fn (ViewInstance $view) => $view->with(
            'unreadNotificationCount', app(NotificationInbox::class)->unreadCount((int) Auth::guard('web')->id()),
        ));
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
        // Public website (SRS part A). Each form counts per visitor (browser session) and, more loosely, per address,
        // so guests sharing the cafe Wi-Fi or a mobile carrier address do not block each other, while scripts sending
        // many orders, bookings, reviews or messages are stopped.
        RateLimiter::for('site-form', fn (Request $request): array => $this->siteLimits($request, 'site-form', 6, 20));
        RateLimiter::for('site-action', fn (Request $request): array => $this->siteLimits($request, 'site-action', 6, 20));
        RateLimiter::for('site-check', fn (Request $request): array => $this->siteLimits($request, 'site-check', 40, 240));
        // Booking codes are short, so only wrong codes count, per address, to stop anyone guessing them (SRS A07.07).
        RateLimiter::for('site-lookup', fn (Request $request): array => [
            Limit::perMinute(10)->by('site-lookup:miss:'.$request->ip())->after(fn (Response $response): bool => $response->getStatusCode() === 404),
            Limit::perHour(60)->by('site-lookup:miss-hour:'.$request->ip())->after(fn (Response $response): bool => $response->getStatusCode() === 404),
        ]);
        // Customer sign-in has its own counters, so customers and staff on the same address never lock each other out.
        RateLimiter::for('customer-login', fn (Request $request): array => [
            Limit::perMinute(5)->by('customer-login:'.Str::lower((string) $request->input('email')).'|'.$request->ip()),
            Limit::perMinute(60)->by('customer-login:ip:'.$request->ip()),
        ]);
        RateLimiter::for('customer-reset', fn (Request $request): array => [
            Limit::perMinute(3)->by('customer-reset:'.Str::lower((string) $request->input('email')).'|'.$request->ip()),
            Limit::perMinute(10)->by('customer-reset:ip:'.$request->ip()),
        ]);
        RateLimiter::for('customer-account', fn (Request $request): Limit => Limit::perMinute(5)->by('customer-account:'.($request->user('customer')?->getAuthIdentifier() ?? $request->ip())));
        RateLimiter::for('demo-login', fn (Request $request): Limit => Limit::perMinute(30)->by('demo-login:'.$request->ip()));
        RateLimiter::for('bank-webhook', fn (Request $request): Limit => Limit::perMinute(120)->by('bank-webhook:'.$request->ip()));
    }

    /**
     * Limits for one public website form: a counter per visitor and a looser one per address, both per route.
     *
     * @return list<Limit>
     */
    private function siteLimits(Request $request, string $name, int $perVisitor, int $perAddress): array
    {
        $target = $request->route()?->getName() ?? $request->path();
        $visitor = $request->hasSession() ? $request->session()->getId() : $request->ip();

        return [
            Limit::perMinute($perVisitor)->by($name.':visitor:'.$target.'|'.$visitor),
            Limit::perMinute($perAddress)->by($name.':ip:'.$target.'|'.$request->ip()),
        ];
    }
}
