<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/**
 * The same users, for routes that Passport protects. A real app picks Sanctum or Passport.
 * This one tests both, and their HasApiTokens traits don't fit in one class.
 */
class PassportUser extends Authenticatable implements OAuthenticatable
{
    use HasApiTokens, HasUuids, SoftDeletes;

    protected $table = 'users';

    /** Only the table with number IDs has deleted_at. A real app leaves this out. */
    public static function bootSoftDeletes(): void
    {
        if (config('harmony.user_ids') === 'number') {
            static::addGlobalScope(new SoftDeletingScope);
        }
    }

    public function uniqueIds()
    {
        return config('harmony.user_ids') === 'number' ? [] : ['id'];
    }
}
