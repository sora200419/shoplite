<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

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
        Password::defaults(fn () => Password::min(8));

        // Login brute-force limit: 5 attempts per minute per (lower-case email, client IP), then
        // 429 with Retry-After. The counter lives in the cache store (Redis outside tests), so
        // every PHP-FPM worker shares it. The 6th attempt is refused even with the right password.
        RateLimiter::for('login', function (Request $request) {
            $email = $request->input('email');
            $email = is_string($email) ? Str::lower(trim($email)) : '';

            return Limit::perMinute(5)->by($email.'|'.$request->ip());
        });

        // Placing and cancelling orders: 10 per minute per user (both share one counter), then 429.
        RateLimiter::for('orders', fn (Request $request) => Limit::perMinute(10)->by('orders|'.$this->who($request)));
        // Payments: 10 per minute per user (replays of one key count too), then 429.
        RateLimiter::for('payments', fn (Request $request) => Limit::perMinute(10)->by('payments|'.$this->who($request)));
        // Cart writes: 60 per minute per user.
        RateLimiter::for('cart', fn (Request $request) => Limit::perMinute(60)->by('cart|'.$this->who($request)));

        // Used as the `can:admin` middleware on the /api/admin routes (routes/api.php).
        Gate::define('admin', fn (User $user): bool => $user->isAdmin());
    }

    /** The logged-in user's id (these routes require login); the client IP otherwise. */
    private function who(Request $request): string
    {
        $user = $request->user();

        return $user instanceof User ? 'user:'.$user->id : 'ip:'.$request->ip();
    }
}
