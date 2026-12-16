<?php

use App\Http\Controllers\Admin\v1\Auth\ShopAuthController;
use Illuminate\Support\Facades\Route;

Route::prefix('shop')->group(function () {
    Route::prefix('v1')->group(function () {

        Route::post('login', [ShopAuthController::class, 'login']);

        // 专门用于刷新 Token 的路由（只允许 Refresh Token）
        Route::middleware([
            'auth:shop',
            'ability:refresh-token'
        ])->post('refresh-token', [ShopAuthController::class, 'refreshToken']);

        Route::middleware(['auth:shop', 'ability:access-api'])->group(function () {
            // 写在 auth:shop middleware 里，才能获取到用户信息
            Route::post('logout', [ShopAuthController::class, 'logout']);

            // 用户管理
            Route::prefix('user')->group(function () {
                Route::get('/info', [ShopAuthController::class, 'getUserInfo']);
                Route::get('/permissions', [ShopAuthController::class, 'getPermissions']);
            });
        });
    });
});
