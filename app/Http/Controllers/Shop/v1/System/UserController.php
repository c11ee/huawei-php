<?php

namespace App\Http\Controllers\Shop\v1\System;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Shop\ShopAdmin;
use App\Traits\RecordsOperationLog;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    use RecordsOperationLog;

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

        $this->transactionWithLog([
            'module'      => 'user',
            'action'      => 'create',
            'target_type' => 'shop_admin',
            'target_name' => $data['username'],
            'description' => '添加员工',
        ], function () use ($data) {
            $shopAdmin = ShopAdmin::create($data);
            $shopAdmin->refresh();

            return [[
                'target_id'  => $shopAdmin->id,
                'new_values' => $this->shopUserSnapshot($shopAdmin),
            ]];
        });

        return ApiResponse::success([]);
    }

    /** 编辑员工（同时支持登录者修改本人信息） */
    public function update(Request $request, int $id)
    {
        $user = $request->user();
        $parent_id = $user->parent_id ?? $user->id;

        // 允许编辑当前主账号下的员工；编辑本人时不限制 parent_id（主账号 parent_id 为空）
        $shopAdmin = ShopAdmin::where('id', $id)
            ->where(function ($query) use ($parent_id, $user, $id) {
                $query->where('parent_id', $parent_id);
                if ($user->id === $id) {
                    $query->orWhere('id', $id);
                }
            })
            ->first();
        if (!$shopAdmin) {
            return ApiResponse::error('员工不存在');
        }

        $isSelf = $shopAdmin->id === $user->id;
        $data = $this->validateData($request, $isSelf);
        // 修改本人信息时保留原有归属、角色与状态（主账号无角色 role_id=0）
        if ($isSelf) {
            $data['parent_id'] = $shopAdmin->parent_id;
            $data['role_id'] = $shopAdmin->role_id;
            $data['status'] = (int) $shopAdmin->status;
        }

        $this->transactionWithLog([
            'module'      => 'user',
            'action'      => 'update',
            'target_type' => 'shop_admin',
            'target_id'   => $shopAdmin->id,
            'target_name' => $shopAdmin->username ?? '',
            'description' => '更新员工',
        ], function () use ($shopAdmin, $data) {
            $oldValues = $this->shopUserSnapshot($shopAdmin);

            $shopAdmin->fill($data);
            $shopAdmin->save();

            return [[
                'old_values' => $oldValues,
                'new_values' => $this->shopUserSnapshot($shopAdmin),
            ]];
        });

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

        $this->transactionWithLog([
            'module'      => 'user',
            'action'      => 'destroy',
            'target_type' => 'shop_admin',
            'target_id'   => $shopAdmin->id,
            'target_name' => $shopAdmin->username ?? '',
            'description' => '删除员工',
        ], function () use ($shopAdmin) {
            $oldValues = $this->shopUserSnapshot($shopAdmin);
            $shopAdmin->delete();

            return [[
                'old_values' => $oldValues,
                'new_values' => [],
            ]];
        });

        return ApiResponse::success([]);
    }

    /**
     * 编辑状态
     */
    public function updateStatus(Request $request)
    {
        $request->validate([
            'ids' => 'required|string',
            'status' => 'required|integer',
        ], [
            'ids.required' => 'ID不能为空',
            'status.required' => '状态不能为空',
            'status.integer' => '状态必须为整数',
        ]);

        $ids = $this->parseIds($request->ids);
        if ($ids === []) {
            return ApiResponse::error('参数错误');
        }

        $data = ['status' => (int) $request->status];

        $updated = 0;

        $this->transactionWithLog([
            'module'      => 'user',
            'action'      => 'updateStatus',
            'target_type' => 'shop_admin',
            'target_name' => implode(',', $ids),
            'description' => '更新员工状态',
        ], function () use ($ids, $data, &$updated) {
            // 更新前记录每条旧状态，用于生成变更前后差异
            $oldStatusMap = ShopAdmin::whereIn('id', $ids)->pluck('status', 'id')->all();
            $updated = ShopAdmin::whereIn('id', $ids)->update($data);

            if ($updated === 0) {
                return [];
            }

            $logs = [];
            $shopAdmins = ShopAdmin::whereIn('id', $ids)->get();
            foreach ($shopAdmins as $shopAdmin) {
                if (!array_key_exists($shopAdmin->id, $oldStatusMap)) {
                    continue;
                }

                $logs[] = [
                    'target_id'   => $shopAdmin->id,
                    'target_name' => $shopAdmin->username ?? '',
                    'old_values'  => ['status' => (int) $oldStatusMap[$shopAdmin->id]],
                    'new_values'  => ['status' => (int) $shopAdmin->status],
                ];
            }

            return $logs;
        });

        if ($updated === 0) {
            return ApiResponse::error('更新失败');
        }

        return ApiResponse::success([], '更新成功');
    }

    /**
     * 员工日志快照（不包含密码）
     */
    private function shopUserSnapshot(ShopAdmin $shopAdmin): array
    {
        return [
            'parent_id'     => $shopAdmin->parent_id,
            'username'      => $shopAdmin->username,
            'contact_phone' => $shopAdmin->contact_phone,
            'role_id'       => $shopAdmin->role_id,
            'status'        => (int) $shopAdmin->status,
        ];
    }

    /**
     * 校验并格式化请求数据
     *
     * @param bool $isSelf 是否登录者修改本人信息（主账号无角色，不校验 role_id）
     */
    private function validateData(Request $request, bool $isSelf = false): array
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
            'role_id'          => $isSelf
                ? ['nullable', 'integer']
                : [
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
            'role_id'          => $validated['role_id'] ?? 0,
            'status'           => $validated['status'],
        ];
        if (!empty($validated['password'] ?? null)) {
            $data['password'] = bcrypt($validated['password']);
        }
        return $data;
    }
}
