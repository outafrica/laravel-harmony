<?php

namespace LaravelHarmony;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;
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

        // Laravel points $this at its own manager inside these callbacks.
        $checkedConfig = $this->checkedConfig(...);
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

        if (class_exists(Passport::class) && $this->app['config']->get('auth.guards.web.driver') === 'harmony') {
            $this->callAfterResolving(Kernel::class, fn (Kernel $kernel) => $kernel->pushMiddleware(CheckPassportCookie::class));
        }

        Auth::extend('harmony', function ($app, $name, array $config) {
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

    protected function checkedConfig($app): Repository
    {
        $config = $app['config'];

        if ($config->get('session.serialization', 'php') !== 'json') {
            throw new RuntimeException('Laravel Harmony needs session.serialization set to "json". PHP serialization would let a forged session create objects.');
        }

        return $config;
    }
}
