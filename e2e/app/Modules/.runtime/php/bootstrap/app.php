<?php

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Nwidart\Modules\Facades\Module;
use Nwidart\Modules\PhpCompanion;

// The PHP companion, as the guide "Run PHP modules in a Go or Rust app" of laravel-harmony-modules makes it.
// It runs the PHP modules of the Rust and Go apps.
$app = PhpCompanion::configure(basePath: dirname(__DIR__))
    ->withExceptions(fn (Exceptions $exceptions) => $exceptions->shouldRenderJsonWhen(
        fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
    ))
    ->booted(function () {
        DB::prohibitDestructiveCommands((bool) env('PROHIBIT_DESTRUCTIVE_COMMANDS'));
        Module::prohibitDestructiveCommands((bool) env('PROHIBIT_DESTRUCTIVE_COMMANDS'));
    })
    ->create();

// What statefulApi() does. A withMiddleware() of its own would start the middleware afresh, without the
// companion's.
$app->afterResolving(Kernel::class, fn ($kernel) => $kernel->prependMiddlewareToGroup('api', EnsureFrontendRequestsAreStateful::class));

return $app;
