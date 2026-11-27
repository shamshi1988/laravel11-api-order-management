<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ProductController;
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
});
