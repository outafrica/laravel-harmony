<?php

namespace LaravelHarmony;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MySqlConnection;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;
use Laravel\Sanctum\Sanctum;
use RuntimeException;

class HarmonyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/harmony.php', 'harmony');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->publishes([__DIR__.'/../config/harmony.php' => config_path('harmony.php')], 'harmony-config');

        if ($this->app->runningInConsole()) {
            $this->commands(CheckCommand::class);
        }

        // Laravel points $this at its own manager inside these callbacks.
        $checkedConfig = $this->checkedConfig(...);
        $checkTokenDates = $this->checkTokenDates(...);
        $ready = fn ($app, SessionHandler $handler) => $app['config']->get('session.encrypt')
            ? $handler->encryptWith($app['encrypter'])
            : $handler;

        Session::extend('harmony', function ($app) use ($checkedConfig, $ready) {
            $config = $checkedConfig($app);

            return $ready($app, new DatabaseSessionHandler(
                fn () => $app['db']->connection($config->get('session.connection')),
                'harmony_sessions',
                (int) $config->get('session.lifetime') * 60,
            ));
        });

        Session::extend('harmony-redis', function ($app) use ($checkedConfig, $ready) {
            $config = $checkedConfig($app);
            $name = $config->get('session.connection') ?? 'default';
            $redis = new RedisManager(
                $app,
                $config->get('database.redis.client', 'phpredis'),
                RedisSessionHandler::plainConfig($config->get('database.redis', []), $name),
            );

            return $ready($app, new RedisSessionHandler(
                fn () => $redis->connection($name),
                (int) $config->get('session.lifetime') * 60,
            ));
        });

        $isUsed = $this->app['config']->get('auth.guards.web.driver') === 'harmony';
        if ($isUsed) {
            Auth::provider('eloquent', AllowedUsers::provider(...));
        }
        if ($isUsed && class_exists(Sanctum::class)) {
            // After the app's own providers, so that this keeps their rule instead of losing to it.
            $this->app->booted(function () {
                if (! Sanctum::$accessTokenAuthenticationCallback instanceof AllowedTokens) {
                    Sanctum::authenticateAccessTokensUsing(new AllowedTokens(Sanctum::$accessTokenAuthenticationCallback));
                }
            });
        }

        if ($isUsed && class_exists(Passport::class)) {
            $this->callAfterResolving(Kernel::class, fn (Kernel $kernel) => $kernel->pushMiddleware(CheckPassportCookie::class));
        }

        $users = $this->app['config']->get('auth.guards.web.provider');
        if ($model = $this->app['config']->get("auth.providers.{$users}.model")) {
            $this->app['events']->listen("eloquent.updated: {$model}", function (Model $user) {
                if ($user instanceof Authenticatable && Auth::hasResolvedGuards() && $user->wasChanged($user->getAuthPasswordName())
                    && ($guard = Auth::guard('web')) instanceof HarmonyGuard) {
                    $guard->passwordChanged($user);
                }
            });
        }

        Auth::extend('harmony', function ($app, $name, array $config) use ($checkTokenDates) {
            if ($name !== 'web') {
                throw new RuntimeException('Only the "web" guard can be shared, because Rust and Go have one session guard.');
            }

            $provider = Auth::createUserProvider($config['provider'] ?? null);
            $userIds = UserIds::tryFrom($app['config']->get('harmony.user_ids'))
                ?? throw new RuntimeException('HARMONY_USER_IDS must be "number", "uuid" or "ulid".');
            if ($provider instanceof EloquentUserProvider
                && ($provider->createModel()->getKeyType() === 'int') !== ($userIds === UserIds::Number)) {
                throw new RuntimeException("HARMONY_USER_IDS is \"{$userIds->value}\", which does not match the ID of {$provider->getModel()}.");
            }

            if (AllowedUsers::view() && ! ($provider instanceof EloquentUserProvider && $provider->getQueryCallback())) {
                throw new RuntimeException('HARMONY_ALLOWED_USERS only works with Laravel\'s "eloquent" user provider.');
            }

            $checkTokenDates($app['config']);

            $guard = new HarmonyGuard(
                $name,
                $provider,
                $app['session.store'],
                rehashOnLogin: $app['config']->get('hashing.rehash_on_login', true),
                timeboxDuration: $app['config']->get('auth.timebox_duration', 200000),
                hashKey: $app['encrypter']->getKey(),
            );
            $guard->setUserIds($userIds);
            $guard->setFingerprintKeys($app['encrypter']->getAllKeys());
            $guard->setCookieJar($app['cookie']);
            $guard->setDispatcher($app['events']);
            if (isset($config['remember'])) {
                $guard->setRememberDuration($config['remember']);
            }
            $guard->setRequest($app->refresh('request', $guard, 'setRequest'));

            return $guard;
        });
    }

    /** Rust and Go need these settings to read the dates of Sanctum's tokens. */
    protected function checkTokenDates(Repository $config): void
    {
        if (! class_exists(Sanctum::class)) {
            return;
        }
        $timezone = $config->get('app.timezone');
        if ($config->get('harmony.timezone') !== $timezone) {
            throw new RuntimeException("Set HARMONY_TIMEZONE to \"{$timezone}\" in every app, the same as app.timezone. Without it, Rust and Go would misread when Sanctum's tokens expire.");
        }
        $connection = (new Sanctum::$personalAccessTokenModel)->getConnection();
        $timezone = $connection->getConfig('timezone');
        if ($connection instanceof MySqlConnection && $config->get('harmony.database_timezone') !== $timezone) {
            throw new RuntimeException($timezone === null
                ? 'Remove HARMONY_DATABASE_TIMEZONE, because the database connection has no "timezone" option.'
                : "Set HARMONY_DATABASE_TIMEZONE to \"{$timezone}\" in every app, the same as the \"timezone\" of the database connection.");
        }
    }

    /** @param Application $app */
    protected function checkedConfig($app): Repository
    {
        $config = $app['config'];

        if ($config->get('session.serialization', 'php') !== 'json') {
            throw new RuntimeException('Laravel Harmony needs session.serialization set to "json". PHP serialization would let a forged session create objects.');
        }

        return $config;
    }
}
