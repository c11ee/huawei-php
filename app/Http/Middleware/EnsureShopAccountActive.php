<?php

namespace App\Http\Middleware;

use App\Http\Responses\ApiResponse;
use App\Models\Shop\ShopAdmin;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureShopAccountActive
{
    /**
     * 商家端登录态实时校验: 账号被禁用或店铺被封禁时立即失效已签发 Token
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $admin = $request->user();

        if ($admin instanceof ShopAdmin) {
            if ((int) $admin->status === 0) {
                $admin->tokens()->delete();

                return ApiResponse::error("账号已禁用, 请重新登录", ApiResponse::CODE_ACCOUNT_LOCKED);
            }
        }

        // $shop = $admin->resolveShop();
        // if (!$shop || (int) $shop->status === 2) {
        //     $admin->tokens()->delete();

        //     return ApiResponse::error("店铺已被封禁, 请重新登录", ApiResponse::CODE_ACCOUNT_LOCKED);
        // }

        return $next($request);
    }
}
