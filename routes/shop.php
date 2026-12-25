<?php

use App\Http\Controllers\Admin\v1\Attachment\AttachmentController;
use App\Http\Controllers\Admin\v1\Attachment\FolderController;
use App\Http\Controllers\Admin\v1\Product\BrandController;
use App\Http\Controllers\Admin\v1\Product\CategoryController;
use App\Http\Controllers\Admin\v1\Product\ProductController;
use App\Http\Controllers\Admin\v1\Product\ProductSpecTemplateController;
use App\Http\Controllers\Admin\v1\Shop\ShopController;
use App\Http\Controllers\Shop\v1\Auth\AuthController;
use App\Http\Controllers\Shop\v1\System\PermissionController;
use App\Http\Controllers\Admin\v1\System\RoleController;
use App\Http\Controllers\Admin\v1\System\OperationLogController;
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

        Route::middleware(['auth:shop', 'ability:access-api', 'shop.active'])->group(function () {
            // 写在 auth:shop middleware 里，才能获取到用户信息
            Route::post('logout', [AuthController::class, 'logout']);

            // 操作日志管理
            Route::prefix('operation-log')->group(function () {
                Route::get('/', [OperationLogController::class, 'index'])->name('shop.operation-log.index')->middleware('can:shop.operation-log.index');
            });

            // 角色管理
            Route::prefix('role')->group(function () {
                Route::get('/', [RoleController::class, 'index'])->name('shop.role.index')->middleware('can:shop.role.index');
                Route::post('/', [RoleController::class, 'store'])->name('shop.role.store')->middleware('can:shop.role.store');
                Route::put('/{id}', [RoleController::class, 'update'])->name('shop.role.update')->middleware('can:shop.role.update');
                Route::delete('/', [RoleController::class, 'destroy'])->name('shop.role.destroy')->middleware('can:shop.role.destroy');
                Route::put('/status', [RoleController::class, 'updateStatus'])->name('shop.role.updateStatus')->middleware('can:shop.role.updateStatus');
                // 权限列表
                Route::get('/permissions', [PermissionController::class, 'index'])->name('shop.role.permissions_index')->middleware('can:shop.role.permissions_index');
            });

            // 员工列表
            Route::prefix('user')->group(function () {
                Route::get('/info', [AuthController::class, 'getUserInfo']);
                Route::get('/permissions', [AuthController::class, 'getPermissions']);

                Route::get('/', [UserController::class, 'index'])->name('shop.user.index')->middleware('can:shop.user.index');
                Route::post('/', [UserController::class, 'store'])->name('shop.user.store')->middleware('can:shop.user.store');
                Route::put('/status', [UserController::class, 'updateStatus'])->name('shop.user.updateStatus')->middleware('can:shop.user.updateStatus');
                Route::put('/profile', [UserController::class, 'updateProfile'])->name('shop.user.updateProfile')->middleware('can:shop.user.updateProfile');
                Route::put('/{id}', [UserController::class, 'update'])->name('shop.user.update')->middleware('can:shop.user.update');
                Route::delete('/{id}', [UserController::class, 'destroy'])->name('shop.user.destroy')->middleware('can:shop.user.destroy');
            });

            // 分类管理
            Route::prefix('category')->group(function () {
                Route::get('/', [CategoryController::class, 'index'])->name('shop.category.index')->middleware('can:shop.category.index');
                // 预留申请
            });

            // 品牌管理
            Route::prefix('brand')->group(function () {
                Route::get('/', [BrandController::class, 'index'])->name('shop.brand.index')->middleware('can:shop.brand.index');
                // 预留申请
            });

            // 规格模板管理
            Route::prefix('spec-template')->group(function () {
                Route::get('/', [ProductSpecTemplateController::class, 'index'])->name('shop.spec-template.index')->middleware('can:shop.spec-template.index');
                Route::post('/', [ProductSpecTemplateController::class, 'store'])->name('shop.spec-template.store')->middleware('can:shop.spec-template.store');
                Route::put('/status', [ProductSpecTemplateController::class, 'updateStatus'])->name('shop.spec-template.updateStatus')->middleware('can:shop.spec-template.updateStatus');
                Route::put('/{id}', [ProductSpecTemplateController::class, 'update'])->name('shop.spec-template.update')->middleware('can:shop.spec-template.update');
                Route::delete('/', [ProductSpecTemplateController::class, 'destroy'])->name('shop.spec-template.destroy')->middleware('can:shop.spec-template.destroy');
            });

            // 商品管理
            Route::prefix('product')->group(function () {
                Route::get('/', [ProductController::class, 'index'])->name('shop.product.index')->middleware('can:shop.product.index');
                Route::post('/', [ProductController::class, 'store'])->name('shop.product.store')->middleware('can:shop.product.store');
                Route::put('/status', [ProductController::class, 'updateStatus'])->name('shop.product.updateStatus')->middleware('can:shop.product.updateStatus');
                Route::put('/restore', [ProductController::class, 'restore'])->name('shop.product.restore')->middleware('can:shop.product.restore');
                Route::put('/update-category', [ProductController::class, 'updateCategory'])->name('shop.product.updateCategory')->middleware('can:shop.product.updateCategory');
                Route::put('/{id}', [ProductController::class, 'update'])->name('shop.product.update')->middleware('can:shop.product.update');
                Route::delete('/', [ProductController::class, 'destroy'])->name('shop.product.destroy')->middleware('can:shop.product.destroy');
                Route::get('/{id}', [ProductController::class, 'show'])->name('shop.product.show')->middleware('can:shop.product.show');
            });

            // 文件夹管理
            Route::prefix('folder')->group(function () {
                Route::get('/tree', [FolderController::class, 'tree'])->name('shop.folder.tree')->middleware('can:shop.folder.tree');
                Route::post('/', [FolderController::class, 'store'])->name('shop.folder.store')->middleware('can:shop.folder.store');
                Route::delete('/', [FolderController::class, 'destroy'])->name('shop.folder.destroy')->middleware('can:shop.folder.destroy');
                Route::put('/{id}', [FolderController::class, 'update'])->name('shop.folder.update')->middleware('can:shop.folder.update');
            });

            // 附件管理
            Route::prefix('attachment')->group(function () {
                Route::get('/', [AttachmentController::class, 'index'])->name('shop.attachment.index')->middleware('can:shop.attachment.index');
                Route::delete('/', [AttachmentController::class, 'destroy'])->name('shop.attachment.destroy')->middleware('can:shop.attachment.destroy');
                Route::put('/restore', [AttachmentController::class, 'restore'])->name('shop.attachment.restore')->middleware('can:shop.attachment.restore');
                Route::put('/update-folder-id', [AttachmentController::class, 'updateFolderId'])->name('shop.attachment.updateFolderId')->middleware('can:shop.attachment.updateFolderId');
                Route::post('/upload', [AttachmentController::class, 'upload'])->name('shop.attachment.upload')->middleware('can:shop.attachment.upload');
            });

            Route::prefix('shop')->group(function () {
                Route::get('/', [ShopController::class, 'show'])->name('shop.info.index')->middleware('can:shop.info.index');
                Route::put('/', [ShopController::class, 'update'])->name('shop.update')->middleware('can:shop.update');
            });
        });
    });
});
