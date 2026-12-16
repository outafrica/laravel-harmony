<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Http\Middleware\CheckToken;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/sanctum', fn (Request $request) => $request->user()->email);
    Route::post('/sanctum', fn (Request $request) => 'posted by '.$request->user()->email);
    Route::get('/sanctum/write', fn (Request $request) => $request->user()->email)->middleware(CheckAbilities::class.':read,write');
});
Route::middleware('auth:api')->group(function () {
    Route::get('/passport', fn (Request $request) => $request->user()->email);
    Route::get('/passport/write', fn (Request $request) => $request->user()->email)->middleware(CheckToken::using('read', 'write'));
});
