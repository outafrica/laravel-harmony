<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Passport::tokensCan(['read' => 'Read', 'write' => 'Write']);
        Passport::authorizationView(fn (array $request) => response()->json(['auth_token' => $request['authToken'], '_token' => csrf_token()]));
    }
}
