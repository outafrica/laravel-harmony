<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The tables of Sanctum and Passport, with user IDs of the kind being tested. */
return new class extends Migration
{
    public function up(): void
    {
        $ids = config('harmony.user_ids');
        Schema::defaultMorphKeyType($ids === 'number' ? 'int' : $ids);
        $userId = fn (Blueprint $table) => match ($ids) {
            'uuid' => $table->foreignUuid('user_id'),
            'ulid' => $table->foreignUlid('user_id'),
            default => $table->foreignId('user_id'),
        };

        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->morphs('tokenable');
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('oauth_clients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->nullableMorphs('owner');
            $table->string('name');
            $table->string('secret')->nullable();
            $table->string('provider')->nullable();
            $table->text('redirect_uris');
            $table->text('grant_types');
            $table->boolean('revoked');
            $table->timestamps();
        });

        Schema::create('oauth_auth_codes', function (Blueprint $table) use ($userId) {
            $table->char('id', 80)->primary();
            $userId($table)->index();
            $table->foreignUuid('client_id');
            $table->text('scopes')->nullable();
            $table->boolean('revoked');
            $table->dateTime('expires_at')->nullable();
        });

        Schema::create('oauth_access_tokens', function (Blueprint $table) use ($userId) {
            $table->char('id', 80)->primary();
            $userId($table)->nullable()->index();
            $table->foreignUuid('client_id');
            $table->string('name')->nullable();
            $table->text('scopes')->nullable();
            $table->boolean('revoked');
            $table->timestamps();
            $table->dateTime('expires_at')->nullable();
        });

        Schema::create('oauth_refresh_tokens', function (Blueprint $table) {
            $table->char('id', 80)->primary();
            $table->char('access_token_id', 80)->index();
            $table->boolean('revoked');
            $table->dateTime('expires_at')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['oauth_refresh_tokens', 'oauth_access_tokens', 'oauth_auth_codes', 'oauth_clients', 'personal_access_tokens'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
