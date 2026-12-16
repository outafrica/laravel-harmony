<?php

namespace LaravelHarmony\Tests;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\DataProvider;
use RedisException;
use RuntimeException;

/** Set SESSION_DRIVER=harmony-redis to run these against Redis. */
class SharedLoginTest extends SharedLoginTestCase
{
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

    public function test_users_without_a_password_do_not_share_a_signature(): void
    {
        DB::table('users')->update(['password' => '']);
        $this->send('POST', '/login-as/1');
        $login = json_decode($this->stored(), true)['_auth']['web'];

        $this->assertSame(hash_hmac('sha256', 'harmony-no-password:1', Crypt::getKey()), $login['fingerprint']);
        $this->assertSame('amina@example.test', $this->send('GET', '/'));
        $this->store(json_encode(['_auth' => ['web' => ['id' => '2'] + $login]]));
        $this->assertSame('guest', $this->send('GET', '/'));

        // As Rust and Go sign it.
        $this->store(json_encode(['_auth' => ['web' => ['id' => '2', 'fingerprint' => hash_hmac('sha256', 'harmony-no-password:2', Crypt::getKey())]]]));
        $this->assertSame('brian@example.test', $this->send('GET', '/'));
        $this->assertSame('no', $this->send('POST', '/login'));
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

    public function test_changing_your_own_password_keeps_only_this_session(): void
    {
        $this->send('POST', '/login', ['remember' => '1']);
        $copy = $this->browser['remember_web'];
        $this->send('POST', '/password/1');

        $this->assertSame('amina@example.test', $this->send('GET', '/'));
        $this->browser = ['remember_web' => $this->browser['remember_web']];
        $this->assertSame('amina@example.test', $this->send('GET', '/'));
        $this->browser = ['remember_web' => $copy];
        $this->assertSame('guest', $this->send('GET', '/'));
    }

    public function test_changing_another_users_password_does_not_touch_this_session(): void
    {
        $this->send('POST', '/login');
        $login = json_decode($this->stored(), true)['_auth'];
        $this->send('POST', '/password/2');

        $this->assertSame($login, json_decode($this->stored(), true)['_auth']);
        $this->assertSame('amina@example.test', $this->send('GET', '/'));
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

        foreach ([['token' => 'x'], ['fingerprint' => 'x'], ['id' => '2'], ['id' => 1], ['expires' => time() - 1], ['expires' => null], ['expires' => 'soon']] as $change) {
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

    #[DataProvider('timezones')]
    public function test_it_refuses_to_start_when_rust_and_go_would_misread_token_dates(array $settings, ?string $problem): void
    {
        $this->settings = $settings + ['database.default' => 'elsewhere', 'session.connection' => 'testing'];
        $this->settings['database.connections.elsewhere'] = ['driver' => 'mysql', 'database' => 'x', 'timezone' => $settings['mysql'] ?? null];
        if ($problem) {
            $this->expectExceptionMessage($problem);
        }
        $this->refreshApplication();

        $this->assertNotNull(Auth::guard('web'));
    }

    public static function timezones(): array
    {
        return [
            'UTC' => [[], null],
            'the same' => [['app.timezone' => 'Africa/Nairobi', 'harmony.timezone' => 'Africa/Nairobi'], null],
            'PHP has another' => [['app.timezone' => 'Africa/Nairobi'], 'Set HARMONY_TIMEZONE to "Africa/Nairobi"'],
            'harmony has another' => [['harmony.timezone' => 'Africa/Nairobi'], 'Set HARMONY_TIMEZONE to "UTC"'],
            'the same for MySQL' => [['mysql' => '+05:30', 'harmony.database_timezone' => '+05:30'], null],
            'MySQL has one' => [['mysql' => '+05:30'], 'Set HARMONY_DATABASE_TIMEZONE to "+05:30"'],
            'MySQL has none' => [['harmony.database_timezone' => '+05:30'], 'Remove HARMONY_DATABASE_TIMEZONE'],
        ];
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
}
