<?php

namespace App\Providers;

use App\Database\PostgresConnection;
use Closure;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use PDO;
use SocialiteProviders\Graph\GraphExtendSocialite;
use SocialiteProviders\Manager\SocialiteWasCalled;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // See PostgresConnection: mail text PostgreSQL would refuse is cleaned
        // on the way in rather than failing the sync (ZERO-149).
        Connection::resolverFor('pgsql', fn (PDO|Closure $connection, string $database, string $prefix, array $config) => new PostgresConnection($connection, $database, $prefix, $config));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(SocialiteWasCalled::class, GraphExtendSocialite::class);

        RateLimiter::for('login', function (Request $request) {
            $limits = [Limit::perMinute(5)->by('ip:'.$request->ip())];
            $email = Str::lower(trim($request->string('email')->toString()));

            if ($email !== '') {
                // Spreading guesses over many IPs still lands on one address (ZERO-135).
                $limits[] = Limit::perMinute(5)->by('email:'.$email);
            }

            return $limits;
        });
    }
}
