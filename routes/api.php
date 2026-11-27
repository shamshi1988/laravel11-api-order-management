<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PaymentWebhookController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ReportController;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:10,1');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:10,1');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('me', [AuthController::class, 'me']);
        Route::post('logout', [AuthController::class, 'logout']);
    });
});

Route::middleware('auth:sanctum')->group(function () {
    // Products – admin: full CRUD; customer: list/view active products only (ProductPolicy)
    Route::get('products', [ProductController::class, 'index'])->can('viewAny', Product::class);
    Route::get('products/{product}', [ProductController::class, 'show'])->can('view', 'product');
    Route::post('products', [ProductController::class, 'store'])->can('create', Product::class);
    Route::match(['put', 'patch'], 'products/{product}', [ProductController::class, 'update'])->can('update', 'product');
    Route::delete('products/{product}', [ProductController::class, 'destroy'])->can('delete', 'product');

    // Orders – customers place & see their own; admins see all (OrderPolicy)
    Route::get('orders', [OrderController::class, 'index'])->can('viewAny', Order::class);
    Route::post('orders', [OrderController::class, 'store'])->can('create', Order::class);
    Route::get('orders/{order}', [OrderController::class, 'show'])->can('view', 'order');

    // Reports – admin only (Gate "view-reports")
    Route::get('reports/top-products', [ReportController::class, 'topProducts'])->can('view-reports');
});

// Payment provider callback – authenticated by HMAC signature, not by token
Route::post('webhooks/payment', PaymentWebhookController::class)
    ->middleware(['webhook.signature', 'throttle:120,1'])
    ->name('webhooks.payment');
