<?php

use App\Http\Controllers\Admin\ProductController as AdminProductController;
use App\Http\Controllers\Admin\UploadController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ProductController;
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

// A product id is 1 to 18 digits: longer numbers do not fit PHP's int, so they get 404 here
// instead of a TypeError (500) in the controller.
Route::pattern('product', '[0-9]{1,18}');

// The catalogue is public (anyone may browse).
Route::get('/products', [ProductController::class, 'index']);
Route::get('/products/{product}', [ProductController::class, 'show']);

// Same bound for order ids.
Route::pattern('order', '[0-9]{1,18}');

// The logged-in user's own cart and orders. Limits (AppServiceProvider): `cart` 60 writes,
// `orders` 10 placements or cancellations and `payments` 10 payments per user per minute, then 429.
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/cart', [CartController::class, 'show']);
    Route::put('/cart/items/{product}', [CartController::class, 'update'])->middleware('throttle:cart');
    Route::delete('/cart/items/{product}', [CartController::class, 'destroy'])->middleware('throttle:cart');

    Route::get('/orders', [OrderController::class, 'index']);
    Route::post('/orders', [OrderController::class, 'store'])->middleware('throttle:orders');
    Route::get('/orders/{order}', [OrderController::class, 'show']);
    Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel'])->middleware('throttle:orders');
    Route::post('/orders/{order}/pay', [OrderController::class, 'pay'])->middleware('throttle:payments');
});

// Product management: admins only (the `admin` Gate in AppServiceProvider).
Route::middleware(['auth:sanctum', 'can:admin'])->prefix('admin')->group(function () {
    Route::post('/uploads', [UploadController::class, 'store']);
    Route::post('/products', [AdminProductController::class, 'store']);
    Route::patch('/products/{product}', [AdminProductController::class, 'update']);
    Route::post('/products/{product}/stock', [AdminProductController::class, 'adjustStock']);
    Route::delete('/products/{product}', [AdminProductController::class, 'destroy']);
});
