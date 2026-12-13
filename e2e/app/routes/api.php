<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/sanctum', fn (Request $request) => $request->user()->email);
    Route::post('/sanctum', fn (Request $request) => 'posted by '.$request->user()->email);
});
Route::middleware('auth:api')->get('/passport', fn (Request $request) => $request->user()->email);
