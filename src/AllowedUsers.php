<?php

namespace LaravelHarmony;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use RuntimeException;

/**
 * Who may log in, beyond what the users table says itself.
 *
 * Rust and Go can't run a PHP model's global scopes. So such rules are in a view that lists the
 * users they allow, and all three languages follow it wherever someone logs in.
 */
class AllowedUsers
{
    /** Rust and Go also find a view with this name when they miss the setting. */
    public const VIEW = 'harmony_allowed_users';

    /**
     * Replaces Laravel's "eloquent" user provider, which every guard and the password broker use.
     *
     * @param  Application  $app
     * @param  array<string, mixed>  $config
     */
    public static function provider($app, array $config): EloquentUserProvider
    {
        $provider = new EloquentUserProvider($app['hash'], $config['model']);
        $model = $provider->createModel();

        if (self::isShared($model)) {
            self::refuseUnknownFilters($model);
            if (self::view()) {
                $provider->withQuery(self::only(...));
            }
        }

        return $provider;
    }

    /**
     * Leaves out everyone that the view doesn't list.
     *
     * @param  Builder<*>  $users
     * @return Builder<*>
     */
    public static function only(Builder $users): Builder
    {
        $connection = $users->getModel()->getConnection();

        return $users->whereIn($users->getModel()->getQualifiedKeyName(), $connection->table(self::view())->select('id'));
    }

    /** Takes any value, since a Sanctum token can belong to a model that isn't a user, such as a team. */
    public static function includes(mixed $user): bool
    {
        if (! $user instanceof Model) {
            return false;
        }

        return ! self::view() || ! self::isShared($user)
            || $user->getConnection()->table(self::view())->where('id', $user->getKey())->exists();
    }

    public static function view(): ?string
    {
        return config('harmony.allowed_users') ?: null;
    }

    public static function model(): ?string
    {
        return config('auth.providers.'.config('auth.guards.web.provider').'.model');
    }

    /** An app may have other kinds of users, which Rust and Go never see. */
    protected static function isShared(Model $model): bool
    {
        $shared = self::model();

        return $shared && $model->getTable() === (new $shared)->getTable();
    }

    protected static function refuseUnknownFilters(Model $model): void
    {
        foreach ($model->getGlobalScopes() as $name => $scope) {
            if (in_array($name, config('harmony.unrelated_scopes', []), true)) {
                continue;
            }
            // Only the SoftDeletes trait adds this scope, and it also adds getDeletedAtColumn().
            if ($scope instanceof SoftDeletingScope && $model->getDeletedAtColumn() === 'deleted_at') { // @phpstan-ignore method.notFound
                continue;
            }

            $filter = match (true) {
                $scope instanceof SoftDeletingScope => "soft deletes in the column \"{$model->getDeletedAtColumn()}\"", // @phpstan-ignore method.notFound
                is_numeric($name) => 'a global scope without a name',
                default => "the global scope \"{$name}\"",
            };

            throw new RuntimeException($model::class." has {$filter}, which Rust and Go don't know. If it decides who may log in, move it to the view that HARMONY_ALLOWED_USERS names. If not, name it in harmony.unrelated_scopes.");
        }
    }
}
