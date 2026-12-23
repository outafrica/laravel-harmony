<?php

namespace App\Providers;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;
use Nwidart\Modules\Facades\Module;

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
        DB::prohibitDestructiveCommands((bool) env('PROHIBIT_DESTRUCTIVE_COMMANDS'));
        Module::prohibitDestructiveCommands((bool) env('PROHIBIT_DESTRUCTIVE_COMMANDS'));
        Passport::tokensCan(['read' => 'Read', 'write' => 'Write']);
        Passport::authorizationView(fn (array $request) => response()->json(['auth_token' => $request['authToken'], '_token' => csrf_token()]));
    }
}
