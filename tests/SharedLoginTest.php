<?php

namespace LaravelHarmony\Tests;

use Illuminate\Database\QueryException;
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
use PHPUnit\Framework\Attributes\DataProvider;
use RedisException;
use RuntimeException;

/** Set SESSION_DRIVER=harmony-redis to run these against Redis. */
class SharedLoginTest extends TestCase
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
            $router->post('/logout-others', function () {
                Auth::logoutOtherDevices('secret');

                return 'ok';
            });
        });
    }

    public function test_a_login_is_stored_in_the_shared_layout(): void
    {
        $this->send('POST', '/login');
        $session = json_decode($this->stored(), true);

        $this->assertSame('1', $session['_auth']['web']['id']);
        $this->assertSame($this->fingerprint(), $session['_auth']['web']['fingerprint']);
        $this->assertSame('amina@example.test', $this->send('GET', '/'));
    }

    public function test_a_session_written_by_another_language_logs_the_user_in(): void
    {
        $this->send('GET', '/');
        $this->store(json_encode(['_token' => 't', '_auth' => ['web' => ['id' => '2', 'fingerprint' => $this->fingerprint(2)]]]));

        $this->assertSame('brian@example.test', $this->send('GET', '/'));
    }

    public static function invalidLogins(): array
    {
        return [
            'another user' => [fn ($good) => ['id' => '2'] + $good],
            'no signature' => [fn ($good) => ['id' => '1']],
            'an empty signature' => [fn ($good) => ['fingerprint' => ''] + $good],
            'a signature that is not text' => [fn ($good) => ['fingerprint' => true] + $good],
            'a numeric ID' => [fn ($good) => ['id' => 1] + $good],
            'a list as the ID' => [fn ($good) => ['id' => ['1']] + $good],
            'an ID with a leading zero' => [fn ($good) => ['id' => '01'] + $good],
            'an ID with letters' => [fn ($good) => ['id' => '1abc'] + $good],
            'text' => [fn ($good) => '1'],
        ];
    }

    #[DataProvider('invalidLogins')]
    public function test_a_forged_login_is_refused(callable $forge): void
    {
        $this->send('GET', '/');
        $this->store(json_encode(['_auth' => ['web' => $forge(['id' => '1', 'fingerprint' => $this->fingerprint()])]]));

        $this->assertSame('guest', $this->send('GET', '/'));
    }

    public function test_a_password_change_ends_sessions_and_remember_cookies(): void
    {
        $this->send('POST', '/login', ['remember' => '1']);
        $remember = $this->browser['remember_web'];
        User::find(1)->forceFill(['password' => Hash::make('new')])->save();

        $this->assertSame('guest', $this->send('GET', '/'));
        $this->browser = ['remember_web' => $remember];
        $this->assertSame('guest', $this->send('GET', '/'));
    }

    public function test_a_copied_session_is_useless_after_logout(): void
    {
        $this->send('POST', '/login');
        $copy = $this->browser;
        $this->send('POST', '/logout');
        $this->browser = $copy;

        $this->assertSame('guest', $this->send('GET', '/'));
    }

    public function test_remember_me_uses_the_shared_cookie_until_logout(): void
    {
        $this->send('POST', '/login', ['remember' => '1']);
        $cookie = $this->browser['remember_web'];
        $this->assertSame(['id', 'token', 'fingerprint', 'expires'], array_keys(json_decode($cookie, true)));

        $this->browser = ['remember_web' => $cookie];
        $this->assertSame('amina@example.test', $this->send('GET', '/'));

        $this->send('POST', '/logout');
        $this->browser = ['remember_web' => $cookie];
        $this->assertSame('guest', $this->send('GET', '/'));
    }

    public function test_a_forged_remember_cookie_is_refused(): void
    {
        $this->send('POST', '/login', ['remember' => '1']);
        $good = json_decode($this->browser['remember_web'], true);

        foreach ([['token' => 'x'], ['fingerprint' => 'x'], ['id' => '2'], ['id' => 1], ['expires' => time() - 1], ['expires' => null]] as $change) {
            $this->browser = ['remember_web' => json_encode($change + $good)];
            $this->assertSame('guest', $this->send('GET', '/'), json_encode($change));
        }
    }

    public function test_logging_out_other_devices_keeps_this_one(): void
    {
        $this->send('POST', '/login');
        $other = $this->browser;
        $this->browser = [];
        $this->send('POST', '/login');
        $this->send('POST', '/logout-others');

        $this->assertSame('amina@example.test', $this->send('GET', '/'));
        $this->browser = $other;
        $this->assertSame('guest', $this->send('GET', '/'));
    }

    public function test_laravels_password_check_accepts_a_new_login_from_another_language(): void
    {
        $this->send('POST', '/login');
        $this->assertSame('amina@example.test', $this->send('GET', '/checked'));

        // Rust and Go replace the login and keep the other values, as they do for any session.
        $this->store(json_encode(['_auth' => ['web' => ['id' => '2', 'fingerprint' => $this->fingerprint(2)]]] + json_decode($this->stored(), true)));

        $this->assertSame('brian@example.test', $this->send('GET', '/checked'));
        $this->assertSame('brian@example.test', $this->send('GET', '/'));
    }

    public function test_laravels_password_check_accepts_the_shared_remember_cookie(): void
    {
        $this->send('POST', '/login', ['remember' => '1']);
        $this->browser = ['remember_web' => $this->browser['remember_web']];

        $this->assertSame('amina@example.test', $this->send('GET', '/checked'));
        $this->assertSame('amina@example.test', $this->send('GET', '/checked'));
    }

    public function test_passports_cookie_needs_the_shared_login(): void
    {
        $this->send('POST', '/login');
        $this->browser['laravel_token'] = $this->passportCookie('1');
        $this->assertSame('kept', $this->send('GET', '/passport-cookie'));

        $browser = $this->browser;
        $this->browser['laravel_token'] = $this->passportCookie('2');
        $this->assertSame('dropped', $this->send('GET', '/passport-cookie'));

        $this->browser['laravel_token'] = 'damaged';
        $this->assertSame('dropped', $this->send('GET', '/passport-cookie'));

        $this->send('POST', '/logout');
        $this->browser = $browser;
        $this->assertSame('dropped', $this->send('GET', '/passport-cookie'));
    }

    public function test_an_unreachable_session_store_is_an_error_and_not_a_logout(): void
    {
        $this->send('POST', '/login');
        $this->browser['laravel_token'] = $this->passportCookie('1');
        $this->settings = ['session.connection' => 'down'];

        $this->expectException($this->usesRedis() ? RedisException::class : QueryException::class);
        $this->send('GET', '/passport-cookie');
    }

    public function test_encrypted_sessions_hide_the_data_and_refuse_plain_text(): void
    {
        $this->settings = ['session.encrypt' => true];
        $this->send('POST', '/login');
        $plain = Crypt::decryptString($this->stored());
        $this->assertStringNotContainsString('_auth', $this->stored());
        $this->assertSame('1', json_decode($plain, true)['_auth']['web']['id']);
        $this->assertSame('amina@example.test', $this->send('GET', '/'));

        $this->store($plain);
        $this->assertSame('guest', $this->send('GET', '/'));
    }

    public function test_logins_survive_a_new_key_only_while_the_old_one_is_kept(): void
    {
        $old = 'base64:'.base64_encode(str_repeat('a', 32));
        $this->send('POST', '/login');
        $this->settings = ['app.key' => 'base64:'.base64_encode(str_repeat('b', 32)), 'app.previous_keys' => [$old]];
        $this->assertSame('amina@example.test', $this->send('GET', '/'));

        $this->settings['app.previous_keys'] = [];
        $this->assertSame('guest', $this->send('GET', '/'));
    }

    public function test_it_refuses_php_serialization(): void
    {
        $this->settings = ['session.serialization' => 'php'];
        $this->expectException(RuntimeException::class);
        $this->send('GET', '/');
    }

    public function test_it_refuses_a_user_id_kind_that_does_not_match_the_model(): void
    {
        $this->settings = ['harmony.user_ids' => 'uuid'];
        $this->expectException(RuntimeException::class);
        $this->send('GET', '/');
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
