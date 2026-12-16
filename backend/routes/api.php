<?php

use App\Http\Controllers\AuthController;
use Illuminate\Support\Facades\Route;

/*
| Every route here is under /api and answers with JSON; errors use the envelope built by
| App\Support\ApiError. Requests from the SPA's origin get a session cookie and a CSRF check
| (Sanctum, see bootstrap/app.php and docs/SECURITY.md).
*/

Route::post('/register', [AuthController::class, 'register']);
// 5 attempts per minute per lower-case email + IP (AppServiceProvider), then 429.
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
});
