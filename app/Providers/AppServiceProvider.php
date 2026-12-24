<?php

namespace App\Providers;

use App\Core\Dates;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Model::shouldBeStrict();
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');   // links stay https even when the host ends the encryption in front of PHP
        }
        if (config('embroidery.trusted_proxies')) {
            TrustProxies::at(config('embroidery.trusted_proxies'));   // so the visitor's real address is used for sign-in limits
        }
        Password::defaults(fn () => Password::min(8)->letters()->numbers());
        Gate::define('admin', fn (User $user) => $user->isAdmin());

        // Requests that change data, per user: generous for fast typing, but stops a runaway script.
        RateLimiter::for('writes', fn (Request $r) => $r->isMethodSafe() ? Limit::none() : Limit::perMinute(240)->by('w'.$r->user()?->id));

        View::composer('layouts.app', function ($view) {
            $view->with('draftsToday', DB::table('daily_bonus_records')->where('work_date', Dates::today())->where('status', 'Draft')->count());
        });
    }
}
