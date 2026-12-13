<?php

// Wait for a busy SQLite file instead of failing, as Laravel Rust and Laravel Go do.
$sqlite = fn (string $database) => ['driver' => 'sqlite', 'database' => $database, 'prefix' => '', 'foreign_key_constraints' => true,
    'busy_timeout' => 5000, 'journal_mode' => 'wal', 'synchronous' => 'normal'];

return ['connections' => [
    'sqlite' => $sqlite((string) env('DB_DATABASE')),
    'sessions' => $sqlite((string) env('SESSION_DATABASE')), // Only for testing SESSION_CONNECTION=sessions.
]];
