<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Http\Middleware\CreateFreshApiToken;

Route::get('/', fn () => view('home'))->middleware(CreateFreshApiToken::class);
Route::get('/login', fn () => view('home'))->name('login');

Route::post('/login', function (Request $request) {
    $valid = $request->validate(['email' => 'required|email', 'password' => 'required']);
    if (! Auth::attempt($valid, $request->boolean('remember'))) {
        throw ValidationException::withMessages(['email' => __('auth.failed')]);
    }
    $request->session()->regenerate();

    return redirect('/');
});
Route::post('/logout', function (Request $request) {
    Auth::logout();
    $request->session()->invalidate();
    $request->session()->regenerateToken();

    return redirect('/');
});
Route::post('/logout-others', function (Request $request) {
    Auth::logoutOtherDevices($request->input('password'));

    return redirect('/');
});
Route::post('/password', function (Request $request) {
    $request->user()->update(['password' => $request->input('password')]);

    return redirect('/');
});
Route::post('/note', function (Request $request) {
    $request->session()->put('note', 'written by php');
    $request->session()->flash('status', 'flashed by php');

    return redirect('/');
});
Route::get('/slow', function (Request $request) {
    sleep(1);
    $request->session()->put('slow', true);

    return 'slow';
});
Route::put('/name', fn (Request $request) => $request->method().' '.$request->input('name'));
Route::post('/upload', fn (Request $request) => $request->input('name').' '.$request->file('file')->getClientOriginalName().' '.hash_file('sha256', $request->file('file')->path()));
