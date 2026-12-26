<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());

        $map = [];
        foreach (glob(app_path('Models/*.php')) as $file) {
            $name = basename($file, '.php');
            if ($name !== 'BaseModel') {
                $map[Str::snake($name)] = 'App\\Models\\'.$name;
            }
        }
        Relation::enforceMorphMap($map);

        // Abilities written as "group.action" are permissions held by the role.
        Gate::before(fn (User $user, string $ability) => str_contains($ability, '.') ? $user->hasPermission($ability) : null);

        Password::defaults(fn () => Password::min(12)->letters()->numbers());

        ResetPassword::createUrlUsing(fn (User $user, string $token) => rtrim(config('app.frontend_url'), '/')
            .'/set-password?'.http_build_query(['token' => $token, 'email' => $user->email]));

        RateLimiter::for('login', fn (Request $r) => [
            Limit::perMinute(5)->by(Str::lower((string) $r->input('email')).'|'.$r->ip()),
            Limit::perMinute(30)->by($r->ip()),
        ]);
        RateLimiter::for('two-factor', fn (Request $r) => Limit::perMinute(5)
            ->by(($r->hasSession() ? $r->session()->get('two_factor.user') : null) ?? $r->user()?->id ?? $r->ip()));
        RateLimiter::for('public', fn (Request $r) => [Limit::perMinute(5)->by('m'.$r->ip()), Limit::perHour(30)->by('h'.$r->ip())]);
        RateLimiter::for('uploads', fn (Request $r) => $r->user('web') ? Limit::perMinute(60)->by($r->user('web')->id) : Limit::perHour(30)->by($r->ip()));
        RateLimiter::for('visit-link', fn (Request $r) => Limit::perMinute(30)->by($r->ip()));
        RateLimiter::for('api', fn (Request $r) => Limit::perMinute(300)->by($r->user()?->id ?: $r->ip()));
    }
}
