<?php

use App\Http\Controllers\Admin\v1\Attachment\AttachmentController;
use App\Http\Controllers\Admin\v1\Product\CategoryController;
use App\Http\Controllers\Api\v1\Address\AddressController;
use App\Http\Controllers\Api\v1\Auth\AuthController;
use App\Http\Controllers\Api\v1\Cart\CartController;
use App\Http\Controllers\Api\v1\Home\HomeController;
use App\Http\Controllers\Api\v1\Shop\ShopApplyController;
use App\Http\Controllers\Api\v1\Ocr\OcrController;
use App\Http\Controllers\Api\v1\Product\ProductController;
use App\Http\Controllers\Api\v1\Search\SearchController;
use App\Http\Controllers\TestController;
use Illuminate\Support\Facades\Route;

require __DIR__ . '/admin.php';
require __DIR__ . '/shop.php';

Route::prefix('api')->group(function () {
    Route::prefix('v1')->group(function () {
        // 分类管理
        Route::prefix('category')->group(function () {
            Route::get('/', [CategoryController::class, 'index']);
        });

        // 首页
        Route::get('home', [HomeController::class, 'index']);

        // 搜索
        Route::get('search', [SearchController::class, 'index']);

        // 测试
        Route::get('test', [TestController::class, 'index']);

        // 商品管理
        Route::prefix('product')->group(function () {
            Route::get('/spec-values/{sku_id}', [ProductController::class, 'getSpecValues']);
            Route::get('/{spu_id}', [ProductController::class, 'show']);
        });

        // 经纬度逆地理编码
        Route::post('address/reverse-geocode', [AddressController::class, 'reverseGeocode'])->middleware('throttle:30,1');

        // 省市区数据
        Route::get('address/area', [AddressController::class, 'getArea']);
        // 热门城市
        Route::get('address/hot-cities', [AddressController::class, 'getHotCities']);

        // 认证
        Route::prefix('auth')->group(function () {
            // 短信验证码接口限制频率，防止被刷
            Route::post('send-login-code', [AuthController::class, 'sendLoginCode'])->middleware('throttle:5,1');
            Route::post('login', [AuthController::class, 'login']);
        });

        // 专门用于刷新 Token 的路由（只允许 Refresh Token）
        Route::middleware([
            'auth:app',
            'ability:refresh-token'
        ])->post('refresh-token', [AuthController::class, 'refreshToken']);

        Route::prefix('common')->group(function () {
            Route::post('/upload', [AttachmentController::class, 'upload']);
        });

        Route::middleware(['auth:app', 'ability:access-api'])->group(function () {
            // 写在 auth:app middleware 里，才能获取到用户信息
            Route::post('logout', [AuthController::class, 'logout']);
            Route::get('user-info', [AuthController::class, 'getUserInfo']);

            Route::prefix('address')->group(function () {
                // 搜索POI 2.0
                Route::post('search-poi', [AddressController::class, 'searchPoi'])->middleware('throttle:30,1');
                Route::post('extract-express', [AddressController::class, 'extractExpress'])->middleware('throttle:30,1');

                // 用户地址管理
                Route::get('/', [AddressController::class, 'index']);
                Route::get('/{id}', [AddressController::class, 'show']);
                Route::post('/', [AddressController::class, 'store']);
                Route::put('/set-default/{id}', [AddressController::class, 'setDefault']);
                Route::put('/{id}', [AddressController::class, 'update']);
                Route::delete('/{id}', [AddressController::class, 'destroy']);
            });

            Route::prefix('cart')->group(function () {
                Route::get('/count', [CartController::class, 'count']);
                Route::get('/', [CartController::class, 'index']);
                Route::post('/', [CartController::class, 'store']);
                Route::put('/checked', [CartController::class, 'updateChecked']);
                Route::put('/quantity/{id}', [CartController::class, 'updateQuantity']);
                Route::delete('/', [CartController::class, 'destroy']);
                Route::put('/spec', [CartController::class, 'updateSpec']);
            });

            Route::prefix('ocr')->group(function () {
                Route::post('/idcard', [OcrController::class, 'recognizeIdcard']);
                Route::post('/business-license', [OcrController::class, 'recognizeBusinessLicense']);
            });

            Route::prefix('shop')->group(function () {
                Route::get('/apply', [ShopApplyController::class, 'index']);
                Route::get('/apply/{id}', [ShopApplyController::class, 'show']);
                Route::post('/apply', [ShopApplyController::class, 'store']);
                Route::post('/apply/cancel', [ShopApplyController::class, 'cancel']);
                Route::put('/apply', [ShopApplyController::class, 'update']);
                Route::post('/apply/activate', [ShopApplyController::class, 'activate']);
            });
        });
    });
});
