<?php

namespace LaravelHarmony\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\ApiTokenCookieFactory;
use LaravelHarmony\HarmonyServiceProvider;
use Orchestra\Testbench\TestCase;

/** Set SESSION_DRIVER=harmony-redis to run these against Redis. */
abstract class SharedLoginTestCase extends TestCase
{
    protected string $database;

    /** @var array<string, mixed> */
    protected array $settings = [];

    /** @var array<string, string> */
    protected array $browser = [];

    protected function setUp(): void
    {
        $this->database = tempnam(sys_get_temp_dir(), 'harmony');
        parent::setUp();

        $this->artisan('migrate')->assertSuccessful();
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('email');
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
        foreach (['amina', 'brian'] as $name) {
            (new User)->forceFill(['email' => "$name@example.test", 'password' => Hash::make('secret')])->save();
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        @unlink($this->database);
    }

    protected function getPackageProviders($app): array
    {
        return [HarmonyServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set([
            'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'auth.guards.web.driver' => 'harmony',
            'auth.providers.users.model' => User::class,
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $this->database,
            'database.redis.options.prefix' => '',
            'hashing.bcrypt.rounds' => 4,
            'session.driver' => getenv('SESSION_DRIVER') ?: 'harmony',
            'session.cookie' => 'harmony_session',
            'session.serialization' => 'json',
            'database.connections.down' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'x', 'username' => 'x', 'password' => ''],
            'database.redis.down' => ['host' => '127.0.0.1', 'port' => 1],
            ...$this->settings,
        ]);
    }

    protected function defineRoutes($router): void
    {
        // Not in the web group, so nothing but CheckPassportCookie looks at the session.
        $router->get('/passport-cookie', fn (Request $request) => $request->cookies->has('laravel_token') ? 'kept' : 'dropped');
        $router->middleware('web')->group(function ($router) {
            $router->get('/', fn () => Auth::user()->email ?? 'guest');
            $router->post('/login', fn (Request $request) => Auth::attempt(
                ['email' => 'amina@example.test', 'password' => 'secret'], $request->boolean('remember'),
            ) ? 'ok' : 'no');
            $router->post('/logout', function (Request $request) {
                Auth::logout();
                $request->session()->invalidate();

                return 'ok';
            });
            $router->middleware('auth.session')->get('/checked', fn () => Auth::user()->email ?? 'guest');
            $router->post('/login-as/{id}', function (int $id) {
                Auth::login(User::findOrFail($id));

                return Auth::user()->email ?? 'guest';
            });
            $router->post('/password/{id}', function (int $id) {
                $name = Auth::user()->email;
                User::findOrFail($id)->forceFill(['password' => Hash::make('new')])->save();

                return $name;
            });
            $router->post('/logout-others', function () {
                Auth::logoutOtherDevices('secret');

                return 'ok';
            });
        });
    }

    /** Sends a request to a fresh app, as a real server would, and keeps the cookies. */
    protected function send(string $method, string $path, array $form = []): string
    {
        $this->refreshApplication();
        $this->defaultCookies = [];
        $response = $this->withoutExceptionHandling()->withCookies($this->browser)->call($method, $path, $form, $this->prepareCookiesForRequest());

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->isCleared()) {
                unset($this->browser[$cookie->getName()]);
            } elseif ($cookie->getName() !== 'XSRF-TOKEN') {
                $this->browser[$cookie->getName()] = $response->getCookie($cookie->getName())->getValue();
            }
        }

        return $response->getContent();
    }

    /** Laravel's tests encrypt each cookie they send, so leave that off here. */
    protected function passportCookie(string $userId): string
    {
        return $this->app->make(ApiTokenCookieFactory::class)->make($userId, 'token')->getValue();
    }

    protected function usesRedis(): bool
    {
        return config('session.driver') === 'harmony-redis';
    }

    protected function redisKey(): string
    {
        return 'harmony_session:'.$this->browser['harmony_session'];
    }

    protected function stored(): string
    {
        return $this->usesRedis()
            ? Redis::connection()->client()->get($this->redisKey())
            : DB::table('harmony_sessions')->where('id', $this->browser['harmony_session'])->value('payload');
    }

    protected function store(string $payload): void
    {
        $this->usesRedis()
            ? Redis::connection()->client()->setex($this->redisKey(), 600, $payload)
            : DB::table('harmony_sessions')->where('id', $this->browser['harmony_session'])->update(['payload' => $payload]);
    }

    protected function fingerprint(int $id = 1): string
    {
        return hash_hmac('sha256', User::find($id)->password, Crypt::getKey());
    }
}
