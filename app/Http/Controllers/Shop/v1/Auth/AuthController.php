<?php

namespace App\Http\Controllers\Shop\v1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Shop\ShopAdmin;
use App\Traits\PermissionPayloadTrait;
use App\Traits\RecordsOperationLog;
use App\Traits\TokenTrait;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    use TokenTrait, PermissionPayloadTrait, RecordsOperationLog;

    /** 登录 */
    public function login(Request $request)
    {
        $request->validate([
            'username' => 'required|string',
            'password' => 'required|string'
        ], [
            'username.required' => '请输入用户名',
            'password.required' => '请输入密码'
        ]);

        $admin = ShopAdmin::where('username', $request->username)->first();
        if (!$admin || !Hash::check($request->password, $admin->password)) {
            $this->recordLoginFail($request, '用户名或密码错误');
            return ApiResponse::error('用户名或密码错误');
        }

        $shop = $admin->resolveShop();

        if ($admin->status === 0) {
            $this->recordLoginFail($request, '账号已禁用', $admin);
            return ApiResponse::error('账号已禁用');
        }

        // if (!$shop || $shop->status === 2) {
        //     $this->recordLoginFail($request, '店铺已封禁', $admin);
        //     return ApiResponse::error('店铺已封禁');
        // }

        $admin->last_login_at = now();
        $admin->save();

        // 登录成功日志（此时尚未建立认证上下文，显式指定操作人与店铺）
        $this->recordOperationLog([
            'operator_id'   => $admin->id,
            'operator_type' => 'shop',
            'operator_name' => $admin->username,
            'shop_id'       => $shop->id,
            'module'        => 'auth',
            'action'        => 'login',
            'target_type'   => 'shop_admin',
            'target_id'     => $admin->id,
            'target_name'   => $admin->username,
            'description'   => '登录商家后台',
        ]);

        return ApiResponse::success(array_merge(
            $this->issueTokens($admin),
            [
                'user_type' => 'shop'
            ]
        ));
    }

    public function refreshToken(Request $request)
    {
        $admin = $request->user();

        if ($admin->status === 0) {
            return ApiResponse::error('账号已禁用');
        }

        if (!$admin->shop || $admin->shop->status === 2) {
            return ApiResponse::error('店铺已封禁');
        }

        $admin->currentAccessToken()->delete();

        return ApiResponse::success($this->issueTokens($admin));
    }

    public function logout(Request $request)
    {
        $admin = $request->user();

        if ($admin) {
            // 删除当前 Token
            $admin->currentAccessToken()->delete();

            $this->recordOperationLog([
                'operator_id'   => $admin->id,
                'operator_type' => 'shop',
                'operator_name' => $admin->username,
                'shop_id'       => $admin->resolveShop()?->id,
                'module'        => 'auth',
                'action'        => 'logout',
                'target_type'   => 'shop_admin',
                'target_id'     => $admin->id,
                'target_name'   => $admin->username,
                'description'   => '退出商家后台',
            ]);
        }

        return ApiResponse::success([], '退出成功');
    }

    /**
     * 记录商家端登录失败日志
     */
    private function recordLoginFail(Request $request, string $reason, ?ShopAdmin $admin = null): void
    {
        $this->recordOperationLog([
            'operator_id'   => $admin?->id,
            'operator_type' => 'shop',
            'operator_name' => $admin ? $admin->username : (string) $request->username,
            'shop_id'       => $admin?->resolveShop()?->id,
            'module'        => 'auth',
            'action'        => 'login',
            'target_type'   => 'shop_admin',
            'target_id'     => $admin?->id ?? 0,
            'target_name'   => $request->username,
            'description'   => '登录失败',
            'status'        => 0,
            'error_msg'     => $reason,
        ]);
    }

    public function getUserInfo(Request $request)
    {
        $admin = $request->user();

        // 子账号没有直接的 shop 关联，需通过主账号获取所属店铺
        $admin->load([
            'shop',
            'parent.shop'
        ]);
        $shop = $admin->resolveShop();

        return ApiResponse::success([
            'id' => $admin->id,
            'user_type' => 'shop',
            'username' => $admin->username,
            'contact_phone' => $admin->contact_phone,
            'role_id' => (int) $admin->role_id,
            'shop_id' => $shop?->id,
            'shop_name' => $shop?->shop_name,
            'shop_logo' => $shop?->shop_logo,
            'status' => $admin->status,
            // 'role_names' => $admin->roles->pluck('name')->implode(','),
        ]);
    }

    public function getPermissions(Request $request)
    {
        $admin = $request->user();

        if (!$admin) {
            return ApiResponse::error('未登录', 401);
        }

        return ApiResponse::success($this->permissionPayload($admin));
    }
}
