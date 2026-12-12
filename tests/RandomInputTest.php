<?php

namespace LaravelHarmony\Tests;

use ErrorException;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Cookie\CookieJar;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Request;
use Illuminate\Session\EncryptedStore;
use Illuminate\Session\Store;
use LaravelHarmony\HarmonyGuard;
use LaravelHarmony\SessionHandler;
use LaravelHarmony\UserIds;
use PHPUnit\Framework\TestCase;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use Throwable;

/**
 * Damages sessions and "remember me" cookies at random. Whatever they hold, loading one never
 * fails, and only the exact ID with the right signature logs anyone in.
 *
 * Set FUZZ_SECONDS to run for longer, and FUZZ_SEED to repeat a run.
 */
class RandomInputTest extends TestCase
{
    private const KEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const ID = 'iiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiiii';

    private Randomizer $random;

    protected function setUp(): void
    {
        // Laravel turns every warning into an exception, so a warning here is a failed page there.
        set_error_handler(fn ($level, $message, $file, $line) => throw new ErrorException($message, 0, $level, $file, $line));
    }

    protected function tearDown(): void
    {
        restore_error_handler();
    }

    public function test_a_damaged_session_never_fails_or_logs_in_the_wrong_user(): void
    {
        $good = [
            '_token' => 't',
            '_previous' => ['url' => 'http://a.test'],
            '_flash' => ['old' => ['errors'], 'new' => ['note']],
            '_auth' => ['web' => ['id' => '1', 'fingerprint' => $this->fingerprint('1')]],
            'errors' => ['default' => ['format' => ':message', 'messages' => ['email' => ['Bad.', 'Worse.']]]],
            'note' => 'hi',
        ];

        $this->repeat($good, function (string $stored) {
            $encrypter = $this->random->getInt(0, 3) === 0 ? new Encrypter(self::KEY, 'aes-256-cbc') : null;
            $handler = $this->handler($encrypter ? $encrypter->encryptString($stored) : $stored);
            $session = $encrypter
                ? new EncryptedStore('s', $handler->encryptWith($encrypter), $encrypter, self::ID, 'json')
                : new Store('s', $handler, self::ID, 'json');

            $session->start();
            $user = $this->guard($session, new Request)->user();
            foreach ($session->get('errors')?->getBags() ?? [] as $bag) {
                foreach ($bag->all() as $message) {
                    $this->require(is_string($message), 'an error message is not text');
                }
            }
            $this->require(is_string($session->token()), 'the token is not text');
            $this->require($session->previousUrl() === null || is_string($session->previousUrl()), 'the previous address is not text');

            $login = json_decode($stored, true)['_auth']['web'] ?? null;
            $this->checkUser($user, $login['id'] ?? null, $login['fingerprint'] ?? null);

            $session->save();
            $saved = $encrypter ? $encrypter->decryptString($handler->stored) : $handler->stored;
            $this->require(is_array(json_decode($saved, true)), 'the saved session is not JSON');

            return $user !== null;
        });
    }

    public function test_a_damaged_remember_cookie_never_fails_or_logs_in_the_wrong_user(): void
    {
        $good = ['id' => '1', 'token' => 'token-1', 'fingerprint' => $this->fingerprint('1'), 'expires' => time() + 100000];

        $this->repeat($good, function (string $cookie) {
            $session = new Store('s', $this->handler(null), self::ID, 'json');
            $session->start();
            $user = $this->guard($session, new Request(cookies: ['remember_web' => $cookie]))->user();

            $data = json_decode($cookie, true);
            $this->checkUser($user, $data['id'] ?? null, $data['fingerprint'] ?? null);
            if ($user) {
                $this->require($data['token'] === 'token-'.$user->getAuthIdentifier(), 'the token is wrong');
                $this->require(! array_key_exists('expires', $data) || (is_int($data['expires']) && $data['expires'] > time()), 'the cookie expired');
            }

            return $user !== null;
        });
    }

    /** The guard compares IDs again, which would hide a mistake here. */
    public function test_only_exact_ids_are_accepted(): void
    {
        $ids = [
            'number' => '42',
            'uuid' => '0190a3f2-7c1e-7abc-8def-0123456789ab',
            'ulid' => '01j1hz5k8v6m3n9p2q4r7s0t1w',
        ];
        foreach (UserIds::cases() as $kind) {
            foreach ($ids as $name => $id) {
                $this->assertSame($name === $kind->value, $kind->accepts($id), "$kind->value $id");
                foreach ([" $id", "$id ", "$id\n", "0$id", "$id\0", "{{$id}}", [$id], 42, null, true, ''] as $bad) {
                    $this->assertFalse($kind->accepts($bad), $kind->value.' '.json_encode($bad));
                }
            }
        }
        foreach (['0', '-1', '+1', '1abc', '1e0', '9223372036854775808'] as $bad) {
            $this->assertFalse(UserIds::Number->accepts($bad), $bad);
        }
    }

    /** Found by the tests above. Each failed a page, or left it without a token for its forms. */
    public function test_damage_that_once_failed_a_page(): void
    {
        $login = ['id' => '1', 'fingerprint' => $this->fingerprint('1')];
        foreach ([
            ['_flash' => ['old' => [['a' => ['b']]], 'new' => [['a']]]],
            ['errors' => null],
            ['errors' => ['default' => ['format' => ':message', 'messages' => ['email' => [['Bad.'], 'Bad.'], 'name' => 'Bad.']]]],
            ['_auth.web' => ['id' => '2', 'fingerprint' => $this->fingerprint('2')]],
        ] as $damage) {
            $session = new Store('s', $this->handler(json_encode($damage + ['_auth' => ['web' => $login]])), self::ID, 'json');
            $session->start();
            $this->assertSame('1', $this->guard($session, new Request)->user()?->getAuthIdentifier());
            $session->save();
        }

        $session = new Store('s', $this->handler(json_encode(['_token' => 't', '_auth' => ['web' => ['id' => '2'] + $login]])), self::ID, 'json');
        $session->start();
        $this->assertNull($this->guard($session, new Request)->user());
        $this->assertSame(40, strlen($session->token()));
    }

    /** @param callable(string): bool $try Says whether the input logged someone in */
    private function repeat(array $good, callable $try): void
    {
        $seed = (int) (getenv('FUZZ_SEED') ?: random_int(1, PHP_INT_MAX));
        $this->random = new Randomizer(new Xoshiro256StarStar($seed));
        $end = microtime(true) + (float) (getenv('FUZZ_SECONDS') ?: 1);
        $runs = $logins = 0;

        $this->assertTrue($try(json_encode($good)), 'the undamaged input must log the user in');
        while (microtime(true) < $end) {
            $input = $this->damage($good);
            try {
                $logins += (int) $try($input);
            } catch (Throwable $e) {
                $this->fail("{$e->getMessage()} at {$e->getFile()}:{$e->getLine()}\nFUZZ_SEED=$seed, input $runs: ".var_export($input, true));
            }
            $runs++;
        }

        $this->assertGreaterThan(0, $logins, 'no damaged input logged in, so the checks above proved little');
        $this->assertLessThan($runs, $logins);
        if (getenv('FUZZ_SECONDS')) {
            fwrite(STDERR, "\n{$this->name()}: ".number_format($runs).' inputs, '.number_format($logins)." still logged in, FUZZ_SEED=$seed\n");
        }
    }

    private function damage(array $good): string
    {
        $data = $good;
        for ($i = $this->random->getInt(0, 4); $i > 0; $i--) {
            $data = $this->damageValue($data);
        }
        $json = json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        for ($i = $this->random->getInt(0, 3) === 0 ? $this->random->getInt(1, 4) : 0; $i > 0 && $json !== ''; $i--) {
            $at = $this->random->getInt(0, strlen($json) - 1);
            $json = match ($this->random->getInt(0, 3)) {
                0 => substr($json, 0, $at),
                1 => substr_replace($json, $this->random->getBytes(1), $at, 1),
                2 => substr_replace($json, $this->pick(['"', '{', '}', '[', ']', ',', ':', '\\', '0', 'null', '1e999', "\0", '\ud800']), $at, 0),
                3 => substr_replace($json, '', $at, $this->random->getInt(1, 8)),
            };
        }

        return $json;
    }

    private function damageValue(mixed $value): mixed
    {
        if (is_array($value) && $value && $this->random->getInt(0, 4) > 0) {
            $key = $this->pick(array_keys($value));
            switch ($this->random->getInt(0, 9)) {
                case 0: unset($value[$key]);
                    break;
                case 1: $value[$this->pick(['', '0', 'web', 'errors', 'default', '_flash', 'a.b', '_auth.web'])] = $value[$key];
                    break;
                default: $value[$key] = $this->damageValue($value[$key]);
            }

            return $value;
        }

        return $this->pick([
            null, true, false, 0, 1, 2, -1, 1.5, 1.0, PHP_INT_MAX, '', '0', '1', '2', '01', ' 1', "1\n", '1abc', '1e0', '+1', '9223372036854775808',
            'errors', '_token', '_auth', [], [[]], [null], ['1'], ['a' => 'b'], [['a' => ['b']]], ['x', ['y']], ['messages' => [], 'format' => ''],
            ['messages' => ['a' => [['b']]], 'format' => ':message'], ['id' => '1'], ['id' => '2', 'fingerprint' => $this->fingerprint('2')],
            $this->fingerprint('1'), $this->fingerprint('2'), 'token-1', 'token-2', is_array($value) ? [$value] : [$value, $value], is_string($value) ? strtoupper($value) : $value,
        ]);
    }

    private function pick(array $choices): mixed
    {
        return $choices[$this->random->getInt(0, count($choices) - 1)];
    }

    private function checkUser(?Authenticatable $user, mixed $id, mixed $fingerprint): void
    {
        if ($user) {
            $this->require($id === $user->getAuthIdentifier(), 'the ID is not exactly the user\'s');
            $this->require($fingerprint === $this->fingerprint($id), 'the signature is wrong');
        }
    }

    /** PHPUnit counts its own assertions, which is slow over millions of inputs. */
    private function require(bool $true, string $problem): void
    {
        if (! $true) {
            throw new ErrorException($problem);
        }
    }

    private function fingerprint(string $id): string
    {
        return hash_hmac('sha256', "password-$id", self::KEY);
    }

    private function guard(Store $session, Request $request): HarmonyGuard
    {
        $guard = new HarmonyGuard('web', $this->users(), $session, $request);
        $guard->setUserIds(UserIds::Number);
        $guard->setFingerprintKeys([self::KEY]);
        $guard->setCookieJar(new CookieJar);

        return $guard;
    }

    private function handler(?string $stored): SessionHandler
    {
        return new class($stored) extends SessionHandler
        {
            public function __construct(public ?string $stored) {}

            protected function fetch(string $id): ?string
            {
                return $this->stored;
            }

            protected function create(string $id, string $payload, ?string $userId): void
            {
                $this->stored = $payload;
            }

            protected function update(string $id, string $payload, ?string $userId): void
            {
                $this->stored = $payload;
            }

            public function destroy(string $id): bool
            {
                $this->stored = null;

                return true;
            }

            public function gc(int $max_lifetime): int
            {
                return 0;
            }
        };
    }

    /** Two users, found as loosely as MySQL finds them. */
    private function users(): UserProvider
    {
        return new class implements UserProvider
        {
            public function retrieveById($identifier)
            {
                $id = (string) (int) $identifier;

                return in_array($id, ['1', '2']) ? new GenericUser(['id' => $id, 'password' => "password-$id", 'remember_token' => "token-$id"]) : null;
            }

            public function retrieveByToken($identifier, $token)
            {
                $user = $this->retrieveById($identifier);

                return $user && hash_equals($user->getRememberToken(), $token) ? $user : null;
            }

            public function updateRememberToken(Authenticatable $user, $token) {}

            public function retrieveByCredentials(array $credentials) {}

            public function validateCredentials(Authenticatable $user, array $credentials)
            {
                return false;
            }

            public function rehashPasswordIfRequired(Authenticatable $user, array $credentials, bool $force = false) {}
        };
    }
}
