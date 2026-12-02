<?php

namespace App\Providers;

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
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('phone-login', function (Request $request): array {
            $limits = [Limit::perMinute(30)->by('ip:'.$request->ip())];
            $phone = $request->input('phone');

            if (is_string($phone) && preg_match('/\A\+[1-9][0-9]{7,14}\z/', $phone)) {
                $limits[] = Limit::perMinute(10)->by('phone:'.hash('sha256', $phone));
            }

            return $limits;
        });
    }
}
