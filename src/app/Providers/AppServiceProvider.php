<?php

namespace App\Providers;

use App\Services\Booking\AllotmentHolds;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One instance per request or job, so ignoring() set around a channel booking reaches the checks.
        $this->app->scoped(AllotmentHolds::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureRateLimiting();
    }

    /**
     * Named limiters used by routes/web.php. Limits are read per request from
     * config('kala.rate_limits') so they can be tuned without a deploy of code.
     */
    private function configureRateLimiting(): void
    {
        $limit = static fn (string $key): int => max(1, (int) config("kala.rate_limits.{$key}"));

        // Coarse per-IP cap on the login endpoint; per-account lockout lives in LoginController.
        RateLimiter::for('login', static fn (Request $request) => Limit::perMinute($limit('login_per_ip_per_minute'))
            ->by('login-ip|' . $request->ip()));

        RateLimiter::for('public-booking', static fn (Request $request) => Limit::perMinute($limit('public_booking_per_minute'))
            ->by('public-booking|' . $request->ip()));

        // Finding a booking by code and email: few honest tries are needed, so guessing stays slow.
        RateLimiter::for('public-manage', static fn (Request $request) => Limit::perMinutes(10, 10)
            ->by('public-manage|' . $request->ip())
            ->response(static fn (Request $request, array $headers) => back()
                ->withErrors(['confirmation_code' => 'Too many attempts. Please try again in a few minutes.'])
                ->withHeaders($headers)));

        // Gallery photos: a page shows several and browsers cache them for a year, so allow plenty.
        RateLimiter::for('public-photos', static fn (Request $request) => Limit::perMinute(600)->by('public-photos|' . $request->ip()));

        // Creating reservations is expensive and holds inventory: keep it tight, answer with a form error.
        RateLimiter::for('public-checkout', static fn (Request $request) => Limit::perMinutes(10, $limit('public_checkout_per_10_minutes'))
            ->by('public-checkout|' . $request->ip())
            ->response(static fn (Request $request, array $headers) => back()
                ->with('error', 'Terlalu banyak percobaan booking dari jaringan Anda. Silakan coba lagi dalam beberapa menit.')
                ->withHeaders($headers)));

        // Providers retry on 429, so a generous cap only stops floods and signature guessing.
        RateLimiter::for('webhooks', static fn (Request $request) => Limit::perMinute($limit('webhooks_per_minute'))
            ->by('webhooks|' . $request->ip()));
    }
}
