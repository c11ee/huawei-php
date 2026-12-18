<?php

use App\Http\Controllers\Shop\v1\Auth\AuthController;
use App\Http\Controllers\Shop\v1\System\PermissionController;
use App\Http\Controllers\Admin\v1\System\RoleController;
use App\Http\Controllers\Shop\v1\System\OperationLogController;
use App\Http\Controllers\Shop\v1\System\UserController;
use Illuminate\Support\Facades\Route;

Route::prefix('shop')->group(function () {
    Route::prefix('v1')->group(function () {

        Route::post('login', [AuthController::class, 'login']);

        // 专门用于刷新 Token 的路由（只允许 Refresh Token）
        Route::middleware([
            'auth:shop',
            'ability:refresh-token'
        ])->post('refresh-token', [AuthController::class, 'refreshToken']);

        Route::middleware(['auth:shop', 'ability:access-api'])->group(function () {
            // 写在 auth:shop middleware 里，才能获取到用户信息
            Route::post('logout', [AuthController::class, 'logout']);

            // 操作日志管理
            Route::prefix('operation-log')->group(function () {
                Route::get('/', [OperationLogController::class, 'index'])->name('shop.operation-log.index')->middleware('can:shop.operation-log.index');
            });

            // 权限管理
            Route::prefix('permissions')->group(function () {
                Route::get('/', [PermissionController::class, 'index'])->name('shop.permissions.index')->middleware('can:shop.permissions.index');
            });

            // 角色管理
            Route::prefix('role')->group(function () {
                Route::get('/', [RoleController::class, 'index'])->name('shop.role.index')->middleware('can:shop.role.index');
                Route::post('/', [RoleController::class, 'store'])->name('shop.role.store')->middleware('can:shop.role.store');
                Route::put('/{id}', [RoleController::class, 'update'])->name('shop.role.update')->middleware('can:shop.role.update');
                Route::delete('/', [RoleController::class, 'destroy'])->name('shop.role.destroy')->middleware('can:shop.role.destroy');
                Route::put('/status', [RoleController::class, 'updateStatus'])->name('shop.role.updateStatus')->middleware('can:shop.role.updateStatus');
            });

            // 员工列表
            Route::prefix('user')->group(function () {
                Route::get('/info', [AuthController::class, 'getUserInfo']);
                Route::get('/permissions', [AuthController::class, 'getPermissions']);

                Route::get('/', [UserController::class, 'index'])->name('shop.user.index')->middleware('can:shop.user.index');
                Route::post('/', [UserController::class, 'store'])->name('shop.user.store')->middleware('can:shop.user.store');
                Route::put('/status', [UserController::class, 'updateStatus'])->name('shop.user.updateStatus')->middleware('can:shop.user.updateStatus');
                Route::put('/{id}', [UserController::class, 'update'])->name('shop.user.update')->middleware('can:shop.user.update');
                Route::delete('/{id}', [UserController::class, 'destroy'])->name('shop.user.destroy')->middleware('can:shop.user.destroy');
            });

            // 商品管理
        });
    });
});
