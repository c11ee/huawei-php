<?php

namespace App\Http\Controllers\Shop\v1\System;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Shop\ShopAdmin;
use App\Traits\BatchOperationTrait;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    use BatchOperationTrait;

    /** 
     * 员工列表, 不包含主账号
     */
    public function index(Request $request)
    {
        $user = $request->user();
        // 是否为主账号
        $isAdmin = $user->parent_id === null;

        $shopAdmins = ShopAdmin::where(function ($query) use ($isAdmin, $user) {
            if (!$isAdmin) {
                $query->where('parent_id', $user->parent_id);
            } else {
                $query->where('parent_id', $user->id);
            }
        })->with('role')->paginate(
            $request->input('limit', 10),
        );

        return ApiResponse::success([
            'data'  => $shopAdmins->items(),
            'page'  => $shopAdmins->currentPage(),
            'total' => $shopAdmins->total(),
        ]);
    }

    /** 添加员工 */
    public function store(Request $request)
    {
        $data = $this->validateData($request);
        ShopAdmin::create($data);
        return ApiResponse::success([]);
    }

    /** 编辑员工 */
    public function update(Request $request, int $id)
    {
        $user = $request->user();
        $parent_id = $user->parent_id ?? $user->id;
        $data = $this->validateData($request);
        $shopAdmin = ShopAdmin::where('id', $id)->where('parent_id', $parent_id)->first();
        if (!$shopAdmin) {
            return ApiResponse::error('员工不存在');
        }

        $shopAdmin->fill($data);
        $shopAdmin->save();

        return ApiResponse::success([]);
    }

    /** 删除员工 */
    public function destroy(Request $request, int $id)
    {
        $user = $request->user();
        // 员工统一挂在主账号下：主账号取自己 id，子账号取自己的 parent_id
        $parent_id = $user->parent_id ?? $user->id;

        // 只能删除当前主账号下的子账号，避免越权删除主账号或其他店铺员工
        $shopAdmin = ShopAdmin::where('id', $id)->where('parent_id', $parent_id)->first();
        if (!$shopAdmin) {
            return ApiResponse::error('员工不存在');
        }

        $shopAdmin->delete();

        return ApiResponse::success([]);
    }

    /**
     * 编辑状态
     */
    public function updateStatus(Request $request)
    {
        return $this->batchUpdateStatus($request, ShopAdmin::class);
    }

    /**
     * 校验并格式化请求数据
     */
    private function validateData(Request $request): array
    {
        $user = $request->user();
        $parent_id = $user->parent_id ?? $user->id;
        // 归属店铺：主账号取自身店铺，子账号取主账号的店铺
        $shop_id = $user instanceof ShopAdmin ? $user->resolveShop()?->id : null;

        $validated = $request->validate([
            'contact_phone'    => ['required', 'size:11', 'regex:/^1[3-9]\d{9}$/'],
            'username'         => [
                'required',
                'string',
                'max:50',
                Rule::unique('shop_admin', 'username')
                    ->ignore($request->route('id'))
            ],
            'role_id'          => [
                'required',
                'integer',
                Rule::exists('roles', 'id')
                    ->where(function ($query) use ($shop_id) {
                        $query->where('guard_name', 'shop')->where('shop_id', $shop_id);
                    }),
            ],
            'password' => [
                $request->isMethod('POST') ? 'required' : 'sometimes',
                'nullable',
                'string',
                'min:8',
                'max:20',
            ],
            'status'           => 'required|in:0,1',
        ]);

        $data = [
            'contact_phone'    => $validated['contact_phone'],
            'username'         => $validated['username'],
            'parent_id'        => $parent_id,
            'role_id'          => $validated['role_id'],
            'status'           => $validated['status'],
        ];
        if (!empty($validated['password'] ?? null)) {
            $data['password'] = bcrypt($validated['password']);
        }
        return $data;
    }
}
