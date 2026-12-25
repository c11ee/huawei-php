<?php

namespace App\Http\Middleware;

use App\Http\Responses\ApiResponse;
use App\Models\System\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccountActive
{
    /**
     * 用户端登录态实时校验: 账号被禁用时立即失效已签发 Token
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User) {
            if ((int) $user->status === 0) {
                $user->tokens()->delete();

                return ApiResponse::error("账号已禁用, 请重新登录", ApiResponse::CODE_ACCOUNT_LOCKED);
            }
        }

        return $next($request);
    }
}
