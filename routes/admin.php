<?php

use App\Http\Controllers\Admin\v1\Attachment\AttachmentController;
use App\Http\Controllers\Admin\v1\Auth\AuthController;
use App\Http\Controllers\Admin\V1\Product\BrandController;
use App\Http\Controllers\Admin\v1\Product\CategoryController;
use App\Http\Controllers\Admin\v1\Attachment\FolderController;
use App\Http\Controllers\Admin\v1\System\PermissionController;
use App\Http\Controllers\Admin\V1\Product\ProductSpecTemplateController;
use App\Http\Controllers\Admin\v1\System\RoleController;
use App\Http\Controllers\Admin\v1\System\UserColumnPreferenceController;
use App\Http\Controllers\Admin\v1\System\UserController;
use App\Http\Controllers\Admin\v1\Product\ProductController;
use App\Http\Controllers\Admin\v1\Shop\ShopAdminController;
use App\Http\Controllers\Admin\v1\Shop\ShopApplyController;
use App\Http\Controllers\Admin\v1\Shop\ShopController;
use App\Http\Controllers\Admin\v1\System\OperationLogController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->group(function () {

    Route::prefix('v1')->group(function () {

        Route::post('login', [AuthController::class, 'login']);

        // 专门用于刷新 Token 的路由（只允许 Refresh Token）
        Route::middleware([
            'auth:sanctum',
            'ability:refresh-token'
        ])->post('refresh-token', [AuthController::class, 'refreshToken']);

        Route::middleware(['auth:sanctum', 'ability:access-api', 'user.active'])->group(function () {
            // 写在 auth:sanctum middleware 里，才能获取到用户信息
            Route::post('logout', [AuthController::class, 'logout']);

            // 操作日志管理
            Route::prefix('operation-log')->group(function () {
                Route::get('/', [OperationLogController::class, 'index'])->name('operation-log.index')->middleware('can:operation-log.index');
            });

            // 权限管理
            Route::prefix('permissions')->group(function () {
                Route::get('/', [PermissionController::class, 'index'])->name('permissions.index')->middleware('can:permissions.index');
                Route::post('/', [PermissionController::class, 'store'])->name('permissions.store')->middleware('can:permissions.store');
                Route::put('/{id}', [PermissionController::class, 'update'])->name('permissions.update')->middleware('can:permissions.update');
                Route::delete('/', [PermissionController::class, 'destroy'])->name('permissions.destroy')->middleware('can:permissions.destroy');
            });

            // 角色管理
            Route::prefix('role')->group(function () {
                Route::get('/', [RoleController::class, 'index'])->name('role.index')->middleware('can:role.index');
                Route::post('/', [RoleController::class, 'store'])->name('role.store')->middleware('can:role.store');
                Route::put('/{id}', [RoleController::class, 'update'])->name('role.update')->middleware('can:role.update');
                Route::delete('/', [RoleController::class, 'destroy'])->name('role.destroy')->middleware('can:role.destroy');
                Route::put('/{id}/status', [RoleController::class, 'updateStatus'])->name('role.updateStatus')->middleware('can:role.updateStatus');
            });

            // 用户管理
            Route::prefix('user')->group(function () {
                Route::get('/info', [AuthController::class, 'getUserInfo']);
                Route::get('/permissions', [AuthController::class, 'getPermissions']);
                Route::get('/', [UserController::class, 'index'])->name('user.index')->middleware('can:user.index');
                Route::post('/', [UserController::class, 'store'])->name('user.store')->middleware('can:user.store');
                Route::put('/{id}', [UserController::class, 'update'])->name('user.update')->middleware('can:user.update');
                Route::delete('/', [UserController::class, 'destroy'])->name('user.destroy')->middleware('can:user.destroy');
                Route::get('/{id}', [UserController::class, 'show'])->name('user.show')->middleware('can:user.show');
                Route::put('/{id}/status', [UserController::class, 'updateStatus'])->name('user.updateStatus')->middleware('can:user.updateStatus');
            });

            // 文件夹管理
            Route::prefix('folder')->group(function () {
                Route::get('/tree', [FolderController::class, 'tree'])->name('folder.tree')->middleware('can:folder.tree');
                Route::post('/', [FolderController::class, 'store'])->name('folder.store')->middleware('can:folder.store');
                Route::delete('/', [FolderController::class, 'destroy'])->name('folder.destroy')->middleware('can:folder.destroy');
                Route::put('/{id}', [FolderController::class, 'update'])->name('folder.update')->middleware('can:folder.update');
            });

            // 附件管理
            Route::prefix('attachment')->group(function () {
                Route::get('/', [AttachmentController::class, 'index'])->name('attachment.index')->middleware('can:attachment.index');
                Route::delete('/', [AttachmentController::class, 'destroy'])->name('attachment.destroy')->middleware('can:attachment.destroy');
                Route::put('/restore', [AttachmentController::class, 'restore'])->name('attachment.restore')->middleware('can:attachment.restore');
                Route::put('/update-folder-id', [AttachmentController::class, 'updateFolderId'])->name('attachment.updateFolderId')->middleware('can:attachment.updateFolderId');
                Route::post('/upload', [AttachmentController::class, 'upload'])->name('attachment.upload')->middleware('can:attachment.upload');
            });

            // 分类管理
            Route::prefix('category')->group(function () {
                Route::get('/', [CategoryController::class, 'index'])->name('category.index')->middleware('can:category.index');
                Route::post('/', [CategoryController::class, 'store'])->name('category.store')->middleware('can:category.store');
                Route::put('/{id}', [CategoryController::class, 'update'])->name('category.update')->middleware('can:category.update');
                Route::delete('/', [CategoryController::class, 'destroy'])->name('category.destroy')->middleware('can:category.destroy');
            });

            // 品牌管理
            Route::prefix('brand')->group(function () {
                Route::get('/', [BrandController::class, 'index'])->name('brand.index')->middleware('can:brand.index');
                Route::post('/', [BrandController::class, 'store'])->name('brand.store')->middleware('can:brand.store');
                Route::put('/status', [BrandController::class, 'updateStatus'])->name('brand.updateStatus')->middleware('can:brand.updateStatus');
                Route::put('/{id}', [BrandController::class, 'update'])->name('brand.update')->middleware('can:brand.update');
                Route::delete('/', [BrandController::class, 'destroy'])->name('brand.destroy')->middleware('can:brand.destroy');
            });

            // 规格模板管理
            Route::prefix('spec-template')->group(function () {
                Route::get('/', [ProductSpecTemplateController::class, 'index'])->name('spec-template.index')->middleware('can:spec-template.index');
                Route::post('/', [ProductSpecTemplateController::class, 'store'])->name('spec-template.store')->middleware('can:spec-template.store');
                Route::put('/status', [ProductSpecTemplateController::class, 'updateStatus'])->name('spec-template.updateStatus')->middleware('can:spec-template.updateStatus');
                Route::put('/{id}', [ProductSpecTemplateController::class, 'update'])->name('spec-template.update')->middleware('can:spec-template.update');
                Route::delete('/', [ProductSpecTemplateController::class, 'destroy'])->name('spec-template.destroy')->middleware('can:spec-template.destroy');
            });

            // 产品管理
            Route::prefix('product')->group(function () {
                Route::get('/', [ProductController::class, 'index'])->name('product.index')->middleware('can:product.index');
                Route::post('/', [ProductController::class, 'store'])->name('product.store')->middleware('can:product.store');
                // 商品审核：独立资源，对应「审核商品」菜单，列表复用商品列表 index 接口
                Route::put('/audit', [ProductController::class, 'audit'])->name('product-audit.audit')->middleware('can:product-audit.audit');
                Route::put('/status', [ProductController::class, 'updateStatus'])->name('product.updateStatus')->middleware('can:product.updateStatus');
                Route::put('/restore', [ProductController::class, 'restore'])->name('product.restore')->middleware('can:product.restore');
                Route::put('/update-category', [ProductController::class, 'updateCategory'])->name('product.updateCategory')->middleware('can:product.updateCategory');
                Route::put('/{id}', [ProductController::class, 'update'])->name('product.update')->middleware('can:product.update');
                Route::delete('/', [ProductController::class, 'destroy'])->name('product.destroy')->middleware('can:product.destroy');
                Route::get('/{id}', [ProductController::class, 'show'])->name('product.show')->middleware('can:product.show');
            });

            // 店铺管理
            Route::prefix('shop')->group(function () {
                // 店铺列表：直接挂 shop 根路由（GET /admin/v1/shop），不再套一层 shop/shop；
                // 路由名不能用 shop.index，permission_sync 里 shop. 前缀归属商家端，故用 shop_list
                Route::get('/', [ShopController::class, 'index'])->name('shop_list.index')->middleware('can:shop_list.index');
                Route::put('/status', [ShopController::class, 'updateStatus'])->name('shop_list.updateStatus')->middleware('can:shop_list.updateStatus');
                Route::prefix('apply')->group(function () {
                    Route::get('/', [ShopApplyController::class, 'index'])->name('shop_apply.index')->middleware('can:shop_apply.index');
                    Route::get('/{id}', [ShopApplyController::class, 'show'])->name('shop_apply.show')->middleware('can:shop_apply.show');
                    Route::put('/', [ShopApplyController::class, 'audit'])->name('shop_apply.audit')->middleware('can:shop_apply.audit');
                });
                // 店铺账号：管理后台维护，权限归属系统端（shop_admin 前缀留给商家端路由）
                Route::prefix('admin')->group(function () {
                    Route::get('/', [ShopAdminController::class, 'index'])->name('shop_account.index')->middleware('can:shop_account.index');
                    Route::post('/', [ShopAdminController::class, 'store'])->name('shop_account.store')->middleware('can:shop_account.store');
                    Route::put('/status', [ShopAdminController::class, 'updateStatus'])->name('shop_account.updateStatus')->middleware('can:shop_account.updateStatus');
                });
            });
        });

        Route::prefix('common')->group(function () {
            Route::get('/user-column-preference/{key}', [UserColumnPreferenceController::class, 'show'])->name('user-column-preference.show');
            Route::post('/user-column-preference', [UserColumnPreferenceController::class, 'store'])->name('user-column-preference.store');
        });
    });
});
