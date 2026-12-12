<?php

return [
    /*
     * How the users table numbers its rows: "number", "uuid" or "ulid". The Rust
     * and Go modules read the same HARMONY_USER_IDS variable.
     */
    'user_ids' => env('HARMONY_USER_IDS', 'number'),
];
