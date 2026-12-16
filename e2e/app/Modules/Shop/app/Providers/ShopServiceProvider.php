<?php

namespace Modules\Shop\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class ShopServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../../resources/views', 'shop');
        Route::middleware('web')->prefix('shop')->group(__DIR__.'/../../routes/web.php');

        // The same Sanctum and Passport routes and tables that the PHP app has. They aren't this module's own,
        // and with "/../" in their path, rolling this module back would take them for its own.
        $app = dirname(__DIR__, 4);
        Route::middleware('api')->prefix('api/shop')->group($app.'/routes/api.php');
        $this->loadMigrationsFrom($app.'/database/migrations/2026_12_13_000000_create_api_token_tables.php');
        Passport::tokensCan(['read' => 'Read', 'write' => 'Write']);
        Passport::authorizationView(fn (array $request) => response()->json(['auth_token' => $request['authToken'], '_token' => csrf_token()]));
    }
}
