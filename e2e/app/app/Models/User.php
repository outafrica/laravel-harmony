<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    use HasApiTokens, HasUuids, Notifiable, SoftDeletes;

    /** Only the table with number IDs has deleted_at. A real app leaves this out. */
    public static function bootSoftDeletes(): void
    {
        if (config('harmony.user_ids') === 'number') {
            static::addGlobalScope(new SoftDeletingScope);
        }
    }

    /** The tests run with each kind of ID, so this follows the package's setting. A real app picks one. */
    public function uniqueIds()
    {
        return config('harmony.user_ids') === 'number' ? [] : ['id'];
    }

    public function newUniqueId()
    {
        return config('harmony.user_ids') === 'ulid' ? strtolower((string) Str::ulid()) : (string) Str::uuid7();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
