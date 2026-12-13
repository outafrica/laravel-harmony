<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\DB;
use Nwidart\Modules\Facades\Module;

// The PHP companion. It runs the PHP modules of an app written in Rust or Go.
return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(health: '/up')
    ->withMiddleware(fn (Middleware $middleware) => $middleware->trustProxies(at: '127.0.0.1'))
    ->withExceptions(fn (Exceptions $exceptions) => null)
    ->booted(function () {
        // The modules package has commands and a switch of its own.
        DB::prohibitDestructiveCommands((bool) env('PROHIBIT_DESTRUCTIVE_COMMANDS'));
        Module::prohibitDestructiveCommands((bool) env('PROHIBIT_DESTRUCTIVE_COMMANDS'));
    })
    ->create();
