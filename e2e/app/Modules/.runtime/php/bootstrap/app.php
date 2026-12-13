<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

// The PHP companion. It runs the PHP modules of an app written in Rust or Go.
return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(health: '/up')
    ->withMiddleware(fn (Middleware $middleware) => $middleware->trustProxies(at: '127.0.0.1'))
    ->withExceptions(fn (Exceptions $exceptions) => null)
    ->create();
