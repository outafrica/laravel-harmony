<?php

// The modules package's own config has the rest. These are the companions that run the Rust and Go modules:
// serve.sh builds them first and names the programs in MODULES_RUST_COMPANION and MODULES_GO_COMPANION.

// What the e2e gives the companions beyond the settings the package passes on for the shared login.
$environment = array_filter([
    'LOG_CHANNEL' => 'stderr',
    'LOG_LEVEL' => 'warn',
    'CACHE_STORE' => 'memory',
    'PROHIBIT_DESTRUCTIVE_COMMANDS' => env('PROHIBIT_DESTRUCTIVE_COMMANDS'),
    // The runs with the sessions in a database of their own.
    'SESSION_CONNECTION' => env('SESSION_CONNECTION'),
    'SESSION_DATABASE_URL' => env('SESSION_CONNECTION') ? 'sqlite://'.base_path('database/'.env('SESSION_CONNECTION').'.sqlite') : null,
    'GOCOVERDIR' => env('GOCOVERDIR'),
    'LLVM_PROFILE_FILE' => env('LLVM_PROFILE_FILE'),
], fn ($value) => $value !== null && $value !== '');

return [
    'companions' => [
        'rust' => [
            'command' => env('MODULES_RUST_COMPANION') ?: ['cargo', 'run', '--'],
            'path' => base_path('Modules/.runtime/rust'),
            'port' => env('MODULES_RUST_PORT', 8701),
            'timeout' => 60,
            'environment' => $environment,
        ],
        'go' => [
            'build' => env('MODULES_GO_COMPANION') ? null : ['go', 'build', '-mod=mod', '-o', 'companion', '.'],
            'command' => env('MODULES_GO_COMPANION') ?: './companion',
            'path' => base_path('Modules/.runtime/go'),
            'port' => env('MODULES_GO_PORT', 8702),
            'timeout' => 60,
            'environment' => $environment,
        ],
    ],
];
