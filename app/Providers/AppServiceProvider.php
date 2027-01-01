<?php

namespace App\Providers;

use App\Models\User;
use App\Oidc\Settings;
use App\Support\Format;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator as DateValidator;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Single sign-on settings that cannot work stop the application at start-up instead of failing later.
        $problems = Settings::problems();
        if ($problems !== []) {
            throw new RuntimeException('Configuration error: '.implode(' ', $problems));
        }

        Date::use(CarbonImmutable::class);
        Model::shouldBeStrict(! $this->app->isProduction());

        Password::defaults(fn () => Password::min(User::MIN_PASSWORD_LENGTH)->max(200));

        // The limit of a date in the form of the person's language. It can also be another field, told by its name.
        foreach (['after', 'after_or_equal', 'before', 'before_or_equal'] as $dateRule) {
            Validator::replacer($dateRule, fn (string $message, string $attribute, string $rule, array $parameters, DateValidator $validator) => str_replace(
                ':date',
                strtotime($parameters[0]) === false ? $validator->getDisplayableAttribute($parameters[0]) : Format::date(Date::parse($parameters[0])),
                $message,
            ));
        }

        $proxies = config('app.trusted_proxies');
        if (is_string($proxies) && trim($proxies) !== '') {
            TrustProxies::at($proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }

        Gate::define('admin', fn (User $user) => $user->isAdmin());
        Gate::define('supervise', fn (User $user) => $user->canSupervise());
        Gate::define('manage-templates', fn (User $user) => $user->canSupervise());

        // Sign-in attempts: per account and IP address, and per IP address overall.
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by(Str::lower((string) $request->input('email')).'|'.$request->ip()),
            Limit::perMinute(20)->by($request->ip()),
        ]);
        RateLimiter::for('setup', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));
        // Single sign-on: the provider checks the passwords, so this only stops a flood. A sign-in takes two requests, and a
        // large office signs in from one network address in the same minutes of the morning. Behind a reverse proxy the
        // address is the person's own only with TRUSTED_PROXIES; without it everybody shares the proxy's.
        RateLimiter::for('sso', fn (Request $request) => Limit::perMinute(300)->by($request->ip()));
    }
}
