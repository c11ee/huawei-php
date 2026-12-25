<?php

namespace App\Http\Controllers\Shop\v1\System;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Shop\ShopAdmin;
use App\Traits\RecordsOperationLog;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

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
        })->with('roles')->paginate(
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
        $roleIds = $this->parseIds($data['role_ids']);
        // role_ids 只用于 spatie 分配角色，不写入 shop_admin 表
        unset($data['role_ids']);

        $this->transactionWithLog([
            'module'      => 'user',
            'action'      => 'create',
            'target_type' => 'shop_admin',
            'target_name' => $data['username'],
            'description' => '添加员工',
        ], function () use ($data, $roleIds) {
            $shopAdmin = ShopAdmin::create($data);
            $shopAdmin->syncRoles($roleIds);

            return [[
                'target_id'  => $shopAdmin->id,
                'new_values' => $this->shopUserSnapshot($shopAdmin),
            ]];
        });

        return ApiResponse::success([]);
    }

    /** 编辑员工（登录者修改本人信息走 updateProfile） */
    public function update(Request $request, int $id)
    {
        $user = $request->user();
        $parent_id = $user->parent_id ?? $user->id;

        // 限制只能编辑当前主账号下的员工; 主账号编辑在 updateProfile
        $shopAdmin = ShopAdmin::where('id', $id)
            ->where(function ($query) use ($parent_id) {
                $query->where('parent_id', $parent_id);
            })
            ->first();
        if (!$shopAdmin) {
            return ApiResponse::error('员工不存在');
        }

        $data = $this->validateData($request);
        $roleIds = $this->parseIds($data['role_ids']);
        // role_ids 只用于 spatie 分配角色，不写入 shop_admin 表
        unset($data['role_ids']);

        $this->transactionWithLog([
            'module'      => 'user',
            'action'      => 'update',
            'target_type' => 'shop_admin',
            'target_id'   => $shopAdmin->id,
            'target_name' => $shopAdmin->username ?? '',
            'description' => '更新员工',
        ], function () use ($shopAdmin, $data, $roleIds) {
            $oldValues = $this->shopUserSnapshot($shopAdmin);

            $shopAdmin->update($data);
            $shopAdmin->syncRoles($roleIds);

            return [[
                'old_values' => $oldValues,
                'new_values' => $this->shopUserSnapshot($shopAdmin),
            ]];
        });

        // 状态改为禁用时立即失效该账号已签发的 Token
        if ((int) $data['status'] === 0) {
            $shopAdmin->tokens()->delete();
        }

        return ApiResponse::success([]);
    }

    /** 编辑个人信息 */
    public function updateProfile(Request $request)
    {
        $user = $request->user();
        $shopAdmin = ShopAdmin::where('id', $user->id)->first();
        if (!$shopAdmin) {
            return ApiResponse::error('员工不存在');
        }

        $validated = $request->validate([
            'contact_phone'    => ['required', 'size:11', 'regex:/^1[3-9]\d{9}$/'],
            'username'         => [
                'required',
                'string',
                'max:50',
                // 忽略自身记录，避免保留原用户名时误判重名
                Rule::unique('shop_admin', 'username')
                    ->ignore($shopAdmin->id)
            ],
            'password' => [
                'sometimes',
                'nullable',
                'string',
                'min:8',
                'max:20',
            ],
        ]);

        $data = [
            'contact_phone' => $validated['contact_phone'],
            'username'      => $validated['username'],
        ];
        // 填写了密码才更新，且必须加密存储，不能直接写入明文
        if (!empty($validated['password'])) {
            $data['password'] = bcrypt($validated['password']);
        }

        $this->transactionWithLog([
            'module'      => 'user',
            'action'      => 'update',
            'target_type' => 'shop_admin',
            'target_id'   => $shopAdmin->id,
            'target_name' => $shopAdmin->username ?? '',
            'description' => '更新员工个人信息',
        ], function () use ($data, $shopAdmin) {
            $oldValues = $this->shopUserSnapshot($shopAdmin);

            $shopAdmin->update($data);
            return [[
                'old_values' => $oldValues,
                'new_values' => $this->shopUserSnapshot($shopAdmin),
            ]];
        });

        return ApiResponse::success([], '更新成功');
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
            // 清理 spatie 角色关联，避免 model_has_roles 残留脏数据
            $shopAdmin->syncRoles([]);
            $shopAdmin->delete();

            return [[
                'old_values' => $oldValues,
                'new_values' => [],
            ]];
        });

        // 账号已删除, 清理其 Token
        $shopAdmin->tokens()->delete();

        return ApiResponse::success([]);
    }

    /**
     * 编辑状态
     */
    public function updateStatus(Request $request)
    {
        $request->validate([
            'ids' => 'required|string',
            'status' => 'required|integer|in:0,1',
        ], [
            'ids.required' => 'ID不能为空',
            'status.required' => '状态不能为空',
            'status.integer' => '状态必须为整数',
            'status.in' => '状态只能为0或1',
        ]);

        $ids = $this->parseIds($request->ids);
        if ($ids === []) {
            return ApiResponse::error('参数错误');
        }

        // 只能操作当前主账号下属的员工，避免越权修改主账号或其他店铺员工
        $user = $request->user();
        $parent_id = $user->parent_id ?? $user->id;

        $data = ['status' => (int) $request->status];

        $updated = 0;
        // 标记「记录均存在且状态已是目标值」的幂等场景，此时 MySQL 影响行数为 0，但不应算失败
        $unchanged = false;

        $this->transactionWithLog([
            'module'      => 'user',
            'action'      => 'updateStatus',
            'target_type' => 'shop_admin',
            'target_name' => implode(',', $ids),
            'description' => '更新员工状态',
        ], function () use ($ids, $parent_id, $data, &$updated, &$unchanged) {
            // 更新前记录每条旧状态，用于生成变更前后差异（限定在当前主账号下属员工）
            $oldStatusMap = ShopAdmin::whereIn('id', $ids)
                ->where('parent_id', $parent_id)
                ->pluck('status', 'id')
                ->all();
            if ($oldStatusMap === []) {
                return [];
            }

            // 只挑出状态需要变更的记录，避免未变化行写入日志
            $changedIds = [];
            foreach ($oldStatusMap as $shopAdminId => $oldStatus) {
                if ((int) $oldStatus !== $data['status']) {
                    $changedIds[] = (int) $shopAdminId;
                }
            }

            // 记录都存在但状态已是目标值：幂等成功，不更新也不写日志
            if ($changedIds === []) {
                $unchanged = true;

                return [];
            }

            $updated = ShopAdmin::whereIn('id', $changedIds)->update($data);

            if ($updated === 0) {
                return [];
            }

            $logs = [];
            $shopAdmins = ShopAdmin::whereIn('id', $changedIds)->get();
            foreach ($shopAdmins as $shopAdmin) {
                $logs[] = [
                    'target_id'   => $shopAdmin->id,
                    'target_name' => $shopAdmin->username ?? '',
                    'old_values'  => ['status' => (int) $oldStatusMap[$shopAdmin->id]],
                    'new_values'  => ['status' => (int) $shopAdmin->status],
                ];
            }

            return $logs;
        });

        if ($updated === 0 && !$unchanged) {
            return ApiResponse::error('更新失败');
        }

        // 禁用后立即失效这些账号已签发的 Token, 已登录的账号下次请求掉出登录
        if ((int) $data['status'] === 0) {
            ShopAdmin::whereIn('id', $ids)
                ->where('parent_id', $parent_id)
                ->get()
                ->each(fn(ShopAdmin $shopAdmin) => $shopAdmin->tokens()->delete());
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
            // syncRoles 会 unset 关联，这里强制重新加载保证新旧快照准确
            'role_ids'      => $shopAdmin->load('roles')->roles->pluck('id')->implode(','),
            'status'        => (int) $shopAdmin->status,
        ];
    }

    /**
     * 校验并格式化请求数据
     */
    private function validateData(Request $request): array
    {
        $user = $request->user();
        $parent_id = $user->parent_id ?? $user->id;
        $roleIds = $this->parseIds($request->role_ids);
        // 归属店铺：主账号取自身店铺，子账号取主账号的店铺
        $shop_id = $user instanceof ShopAdmin ? $user->resolveShop()?->id : null;

        if ($shop_id === null || $roleIds === []) {
            throw ValidationException::withMessages([
                'role_ids' => ['请选择角色'],
            ]);
        }

        $matched = Role::query()
            ->whereIn('id', $roleIds)
            ->where('guard_name', 'shop')
            ->where('shop_id', $shop_id)
            ->get();

        // 传入的每个角色都必须存在且属于当前店铺
        if ($matched->count() !== count($roleIds)) {
            throw ValidationException::withMessages([
                'role_ids' => ['角色不存在或不属于当前店铺'],
            ]);
        }

        $validated = $request->validate([
            'contact_phone' => ['required', 'size:11', 'regex:/^1[3-9]\d{9}$/'],
            'username'      => [
                'required',
                'string',
                'max:50',
                Rule::unique('shop_admin', 'username')
                    ->ignore($request->route('id'))
            ],
            'role_ids'      => ['required', 'string'],
            'password' => [
                $request->isMethod('POST') ? 'required' : 'sometimes',
                'nullable',
                'string',
                'min:8',
                'max:20',
            ],
            'status' => 'required|in:0,1',
        ], [
            'role_ids.required' => '请选择角色',
        ]);

        $data = [
            'contact_phone' => $validated['contact_phone'],
            'username'      => $validated['username'],
            'parent_id'     => $parent_id,
            // 仅用于控制器内 syncRoles，不落库
            'role_ids'      => implode(',', $matched->pluck('id')->all()),
            'status'        => $validated['status'],
        ];
        if (!empty($validated['password'] ?? null)) {
            $data['password'] = bcrypt($validated['password']);
        }
        return $data;
    }
}
