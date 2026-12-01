<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// The token-checked "who am I" the Dot SSO rollout relies on (tests/Feature/Sso). EA-8 (S-05): it answers with the three
// fields a caller needs, never the whole user row.
Route::get('/user', function (Request $request) {
    $user = $request->user();

    return ['id' => $user->id, 'name' => $user->name, 'email' => $user->email];
})->middleware('auth:sanctum');
