<?php

return [
    /*
     * How the users table numbers its rows: "number", "uuid" or "ulid". The Rust
     * and Go modules read the same HARMONY_USER_IDS variable.
     */
    'user_ids' => env('HARMONY_USER_IDS', 'number'),

    /*
     * The view or table whose "id" column lists everyone who may log in, if you have
     * rules of your own, such as banned users. Give it to the Rust and Go modules too.
     */
    'allowed_users' => env('HARMONY_ALLOWED_USERS'),

    /*
     * Global scopes of your user model that don't decide who may log in, by name or
     * class. PHP refuses to start if it has others, because Rust and Go don't know them.
     */
    'unrelated_scopes' => [],

    /*
     * These say which clock Sanctum's dates are written in, so Rust and Go can read
     * them. "timezone" must be the same as app.timezone. "database_timezone" is for
     * MySQL and MariaDB, and must be the same as the connection's "timezone" option.
     * Leave it out if the connection has none.
     */
    'timezone' => env('HARMONY_TIMEZONE', 'UTC'),
    'database_timezone' => env('HARMONY_DATABASE_TIMEZONE'),
];
