<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/**
 * The same users, for routes that Passport protects. A real app picks Sanctum or Passport.
 * This one tests both, and their HasApiTokens traits don't fit in one class.
 */
class PassportUser extends Authenticatable implements OAuthenticatable
{
    use HasApiTokens, HasUuids;

    protected $table = 'users';

    public function uniqueIds()
    {
        return config('harmony.user_ids') === 'number' ? [] : ['id'];
    }
}
