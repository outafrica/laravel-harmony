<?php

use App\ForwardToModule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Every enabled module in another language owns its URL prefix on the root domain.
foreach (glob(base_path('Modules/*/module.json')) as $file) {
    $module = json_decode(file_get_contents($file), true);
    $port = ['rust' => 8701, 'go' => 8702][$module['language'] ?? 'php'] ?? null;

    if ($port) {
        Route::any($module['routes']['prefix'].'/{path?}', fn (Request $request) => app(ForwardToModule::class)($request, $port))
            ->where('path', '.*');
    }
}
