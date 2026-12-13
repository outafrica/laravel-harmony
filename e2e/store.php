<?php

// Lets test.py look at and damage stored sessions, whichever store the app uses.
// Reads one JSON request per line and answers each with one line of JSON.

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\ClientRepository;
use Laravel\Sanctum\PersonalAccessToken;
use LaravelHarmony\RedisSessionHandler;

chdir(__DIR__.'/app');
require 'vendor/autoload.php';
(require 'bootstrap/app.php')->make(Kernel::class)->bootstrap();

$redis = null;
if (config('session.driver') === 'harmony-redis') {
    $redis = new Redis;
    $redis->connect(config('database.redis.default.host'), (int) config('database.redis.default.port'));
}
$prefix = RedisSessionHandler::PREFIX;
$keys = fn () => $redis->keys($prefix.'*');
$table = fn () => DB::connection(config('session.connection'))->table('harmony_sessions');
$encrypted = config('session.encrypt');
$readable = function ($session) use ($encrypted) {
    $session = (array) $session;
    $session['raw'] = $session['payload'];
    $session['payload'] = $encrypted ? Crypt::decryptString($session['payload']) : $session['payload'];

    return $session;
};
$save = fn ($value) => $redis
    ? array_map(fn ($key) => $redis->set($key, $value, ['xx', 'keepttl']), $keys())
    : $table()->update(['payload' => $value]);

$sessions = fn () => array_map($readable, $redis
    ? array_map(fn ($key) => ['id' => substr($key, strlen($prefix)), 'payload' => $redis->get($key), 'ttl' => $redis->ttl($key)], $keys())
    : $table()->orderByDesc('last_activity')->get()->all());

while ($line = fgets(STDIN)) {
    [$action, $value] = json_decode($line, true);
    $answer = match ($action) {
        'sessions' => $sessions(),
        'clear' => $redis ? $redis->del($keys()) : $table()->delete(),
        'payload' => $save($encrypted ? Crypt::encryptString($value) : $value),
        'raw' => $save($value),
        'cookie' => Crypt::encryptString(CookieValuePrefix::create($value[0], Crypt::getKey()).$value[1]),
        'read cookie' => CookieValuePrefix::remove(Crypt::decryptString(urldecode($value))),
        'fingerprint' => hash_hmac('sha256', DB::table('users')->where('email', $value)->value('password'), Crypt::getKey()),
        'users' => DB::table('users')->orderBy('email')->get(['id', 'remember_token'])->map(fn ($user) => ['id' => (string) $user->id, 'token' => $user->remember_token]),
        'expire' => $redis
            ? array_map(fn ($key) => $redis->pexpire($key, 1), $keys())
            : $table()->decrement('last_activity', 7300),
        'passwords' => DB::table('users')->orderBy('email')->pluck('password'),
        'password' => DB::table('users')->where('email', 'amina@example.test')->update(['password' => $value]),
        // [email, abilities, changes to the stored token]
        'token' => (function () use ($value) {
            $token = User::where('email', $value[0])->sole()->createToken('phone', $value[1]);
            DB::table('personal_access_tokens')->where('id', $token->accessToken->id)->update($value[2] ?: ['name' => 'phone']);

            return $token->plainTextToken;
        })(),
        'used' => ($at = PersonalAccessToken::findToken($value)->last_used_at) ? abs($at->diffInSeconds(now())) : null, // Seconds ago
        'date' => now()->addMinutes($value)->toDateTimeString(),
        'update' => DB::table($value[0])->where('id', $value[1])->update($value[2]),
        'public key' => file_get_contents(storage_path('oauth-public.key')),
        'machine' => (function () {
            $client = app(ClientRepository::class)->createClientCredentialsGrantClient('Machine');

            return [$client->getKey(), $client->plainSecret];
        })(),
        'client' => app(ClientRepository::class)->createAuthorizationCodeGrantClient('Phone', [$value], confidential: false)->getKey(),
        'info' => [config('database.default'), config('session.driver'), config('harmony.user_ids'), $encrypted, config('session.connection'), DB::connection()->getServerVersion(), trim(config('app.timezone').' '.config('harmony.database_timezone'))],
    };
    echo json_encode($answer), "\n";
}
