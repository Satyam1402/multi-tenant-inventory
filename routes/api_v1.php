<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\ProductController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:auth')->group(function () {
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/register', [AuthController::class, 'register']);
});

Route::middleware('auth:api')->group(function () {

    Route::get('/me', [AuthController::class, 'me']);

    Route::post('/logout', [AuthController::class, 'logout']);

    Route::post('/refresh', [AuthController::class, 'refresh']);

});

/*
|--------------------------------------------------------------------------
| Tenant + Role protected routes
|--------------------------------------------------------------------------
| `auth:api` authenticates the request, `tenant` resolves the tenant from
| the authenticated user and binds it for the rest of the request, and
| `role:...` restricts the route to the given role(s).
*/
Route::middleware(['auth:api', 'tenant'])->group(function () {

    // Admin and Staff can both read products/orders.
    Route::middleware('role:Admin,Staff')->group(function () {
        Route::get('/products', [ProductController::class, 'index']);
        Route::get('/products/{id}', [ProductController::class, 'show']);

        Route::get('/orders', [OrderController::class, 'index']);
        Route::get('/orders/{id}', [OrderController::class, 'show']);
        Route::post('/orders', [OrderController::class, 'store']);
    });

    // Only Admins can create, update or delete products; confirm or cancel orders.
    Route::middleware('role:Admin')->group(function () {
        Route::post('/products', [ProductController::class, 'store']);
        Route::put('/products/{id}', [ProductController::class, 'update']);
        Route::delete('/products/{id}', [ProductController::class, 'destroy']);

        Route::patch('/orders/{id}/confirm', [OrderController::class, 'confirm']);
        Route::patch('/orders/{id}/cancel', [OrderController::class, 'cancel']);
    });

});
