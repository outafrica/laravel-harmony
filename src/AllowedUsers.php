<?php

namespace LaravelHarmony;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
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

    /** Replaces Laravel's "eloquent" user provider, which every guard and the password broker use. */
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

    /** Leaves out everyone that the view doesn't list. */
    public static function only(Builder $users): Builder
    {
        $connection = $users->getModel()->getConnection();

        return $users->whereIn($users->getModel()->getQualifiedKeyName(), $connection->table(self::view())->select('id'));
    }

    public static function includes(?Authenticatable $user): bool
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
            if ($scope instanceof SoftDeletingScope && $model->getDeletedAtColumn() === 'deleted_at') {
                continue;
            }

            $filter = match (true) {
                $scope instanceof SoftDeletingScope => "soft deletes in the column \"{$model->getDeletedAtColumn()}\"",
                is_numeric($name) => 'a global scope without a name',
                default => "the global scope \"{$name}\"",
            };

            throw new RuntimeException($model::class." has {$filter}, which Rust and Go don't know. If it decides who may log in, move it to the view that HARMONY_ALLOWED_USERS names. If not, name it in harmony.unrelated_scopes.");
        }
    }
}
