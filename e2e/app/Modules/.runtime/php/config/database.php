<?php

// Wait for a busy SQLite file instead of failing, as Laravel Rust and Laravel Go do.
$sqlite = fn (string $database) => ['driver' => 'sqlite', 'database' => $database, 'prefix' => '', 'foreign_key_constraints' => true,
    'busy_timeout' => 5000, 'journal_mode' => 'wal', 'synchronous' => 'normal'];

$mysql = (require base_path('vendor/laravel/framework/config/database.php'))['connections']['mysql'];

return ['connections' => [
    'mysql' => ['timezone' => env('HARMONY_DATABASE_TIMEZONE')] + $mysql,
    'sqlite' => $sqlite((string) env('DB_DATABASE')),
    'sessions' => $sqlite((string) env('SESSION_DATABASE')), // Only for testing SESSION_CONNECTION=sessions.
]];
