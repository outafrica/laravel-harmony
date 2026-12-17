<?php

namespace LaravelHarmony\Tests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use LaravelHarmony\AllowedTokens;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** Rules about who may log in, which a view holds so that all three languages follow them. */
class AllowedUsersTest extends SharedLoginTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::table('users', fn ($table) => $table->timestamp('banned_at')->nullable());
        DB::statement('create view harmony_allowed_users as select id from users where banned_at is null');
        $this->settings = ['harmony.allowed_users' => 'harmony_allowed_users'];
    }

    protected function tearDown(): void
    {
        Sanctum::$accessTokenAuthenticationCallback = null;
        parent::tearDown();
    }

    protected function ban(int $id, bool $banned = true): void
    {
        DB::table('users')->where('id', $id)->update(['banned_at' => $banned ? now() : null]);
    }

    public function test_a_banned_user_is_out_everywhere_until_the_ban_ends(): void
    {
        $this->send('POST', '/login', ['remember' => '1']);
        $this->assertSame('amina@example.test', $this->send('GET', '/'));
        $remembered = ['remember_web' => $this->browser['remember_web']];
        $this->ban(1);

        $this->assertSame('guest', $this->send('GET', '/'));
        $this->browser = $remembered;
        $this->assertSame('guest', $this->send('GET', '/'));
        $this->browser = [];
        $this->assertSame('no', $this->send('POST', '/login'));

        $this->ban(1, false);
        $this->assertSame('ok', $this->send('POST', '/login'));
        $this->assertSame('amina@example.test', $this->send('GET', '/'));
    }

    public function test_a_refused_login_does_not_let_an_ended_session_count(): void
    {
        $this->send('POST', '/login');
        User::find(1)->forceFill(['password' => 'changed elsewhere'])->saveQuietly();
        $this->ban(2);

        // The route asks for the user right after the refused login, before anything else checked the session.
        $this->assertSame('guest', $this->send('POST', '/login-as/2'));
    }

    public function test_code_that_logs_in_a_banned_user_itself_logs_nobody_in(): void
    {
        $this->ban(2);
        $this->assertSame('guest', $this->send('POST', '/login-as/2'));
        $this->assertSame('guest', $this->send('GET', '/'));
        $this->assertSame('amina@example.test', $this->send('POST', '/login-as/1'));
    }

    public function test_pages_can_still_list_banned_users(): void
    {
        $this->ban(2);
        $this->refreshApplication();

        $this->assertCount(2, User::all());
    }

    public function test_sanctums_own_rule_is_kept_and_banned_users_are_refused(): void
    {
        $this->ban(2);
        $this->refreshApplication();
        [$amina, $brian] = [(object) ['tokenable' => User::find(1)], (object) ['tokenable' => User::find(2)]];

        $this->assertInstanceOf(AllowedTokens::class, $check = Sanctum::$accessTokenAuthenticationCallback);
        $this->assertTrue($check($amina, true));
        $this->assertFalse($check($amina, false));
        $this->assertFalse($check($brian, true));
        $this->assertFalse($check((object) ['tokenable' => null], true));
        $this->assertTrue($check((object) ['tokenable' => new Team], true), 'A token of a team is no user, so the view does not decide');

        $this->assertFalse((new AllowedTokens(fn () => false))($amina, true));
        $this->assertTrue((new AllowedTokens(fn () => true))($amina, false));
        $this->assertFalse((new AllowedTokens(fn () => true))($brian, true));
    }

    public function test_a_missing_view_is_an_error_and_not_an_open_door(): void
    {
        $this->send('POST', '/login');
        DB::statement('drop view harmony_allowed_users');

        $this->expectExceptionMessage('harmony_allowed_users');
        $this->send('GET', '/');
    }

    #[DataProvider('models')]
    public function test_it_refuses_filters_that_rust_and_go_do_not_know(string $model, array $unrelated, ?string $problem): void
    {
        $this->settings += ['auth.providers.users.model' => $model, 'harmony.unrelated_scopes' => $unrelated];
        if ($problem) {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage($problem);
        }
        $this->refreshApplication();

        $this->assertNotNull(Auth::guard('web'));
    }

    public static function models(): array
    {
        return [
            'soft deletes' => [SoftDeletedUser::class, [], null],
            'soft deletes in another column' => [RemovedUser::class, [], 'removed_at'],
            'a filter' => [FilteredUser::class, [], '"active"'],
            'a filter that has nothing to do with logins' => [FilteredUser::class, ['active'], null],
            'a filter without a name' => [UnnamedFilterUser::class, [], 'without a name'],
        ];
    }

    public function test_the_check_command_compares_php_with_rust_and_go(): void
    {
        $this->ban(2);
        $this->refreshApplication();
        $this->artisan('harmony:check')->expectsOutputToContain('1 of 2 users')->assertSuccessful();

        // Called unrelated, but it leaves Amina out, and only in PHP.
        $this->settings += ['auth.providers.users.model' => FilteredUser::class, 'harmony.unrelated_scopes' => ['active']];
        $this->refreshApplication();
        $this->artisan('harmony:check')->expectsOutputToContain('Only Rust and Go let these users in: 1')->assertFailed();

        $this->settings['harmony.unrelated_scopes'] = [];
        $this->refreshApplication();
        $this->artisan('harmony:check')->expectsOutputToContain('"active"')->assertFailed();

        $this->settings = [];
        $this->refreshApplication();
        $this->artisan('harmony:check')->expectsOutputToContain('HARMONY_ALLOWED_USERS')->assertFailed();
    }
}

class Team extends Model
{
    protected $table = 'teams';
}

class SoftDeletedUser extends User
{
    use SoftDeletes;

    protected $table = 'users';
}

class RemovedUser extends SoftDeletedUser
{
    const DELETED_AT = 'removed_at';
}

class FilteredUser extends User
{
    protected $table = 'users';

    protected static function booted(): void
    {
        static::addGlobalScope('active', fn ($query) => $query->where('email', '<>', 'amina@example.test'));
    }
}

class UnnamedFilterUser extends User
{
    protected $table = 'users';

    protected static function booted(): void
    {
        static::addGlobalScope(fn ($query) => $query->whereNotNull('email'));
    }
}
