<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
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
        RateLimiter::for('login', function (Request $request) {
            $username = $request->input('username');
            $username = is_string($username) ? Str::lower($username) : '';
            $ipAddress = $request->ip() ?? 'unknown';

            return [
                Limit::perMinute(5)
                    ->by(Str::transliterate($username.'|'.$ipAddress))
                    ->after(fn ($response) => $response->status() === 422),
                Limit::perMinute(30)->by('ip:'.$ipAddress),
            ];
        });
    }
}
