<?php

namespace App\Http\Controllers\Admin\v1\System;

use App\Http\Controllers\Controller;
use App\Http\Requests\RoleRequest;
use App\Http\Responses\ApiResponse;
use App\Traits\RecordsOperationLog;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RoleController extends Controller
{
    use RecordsOperationLog;
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        // 系统端返回 null，商家端返回所属店铺 ID
        $shopId = $this->resolveShopId($request);

        // 预加载 permissions 关联关系
        $query = Role::query()->with('permissions');

        // 搜索（分组，避免 orWhere 破坏后续店铺过滤条件）
        if ($request->keyword) {
            $query->where(function ($q) use ($request) {
                $q->where('name', 'like', '%' . $request->keyword . '%')
                    ->orWhere('description', 'like', '%' . $request->keyword . '%');
            });
        }
        if ($shopId) {
            $query->where('guard_name', 'shop')->where('shop_id', $shopId);
        } else {
            $query->where('guard_name', 'sanctum');
        }

        $list = $query->paginate(
            $request->input('limit', 10),
        );

        $data = collect($list->items())->map(function ($item) {
            return [
                'id'          => $item->id,
                'name'        => $item->name,
                'status'      => $item->status,
                'description' => $item->description,
                'user_count'  => $item->users()->count(),
                // 权限ID列表
                'permission_ids' => $item->permissions->pluck('id'),
                'created_at'     => $this->serializeDate($item->created_at),
                'updated_at'     => $this->serializeDate($item->updated_at),
                'created_at_ts'  => $item->created_at?->timestamp ?? 0,
                'updated_at_ts'  => $item->updated_at?->timestamp ?? 0,
            ];
        })->toArray();

        return ApiResponse::success([
            'data' => $data,
            'page' => $list->currentPage(),
            'total' => $list->total(),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(RoleRequest $request)
    {
        $this->transactionWithLog([
            'module'      => 'role',
            'action'      => 'create',
            'target_type' => 'role',
            'target_name' => $request->name ?? '',
            'description' => '添加角色',
        ], function () use ($request) {
            // 创建角色
            $role = Role::create([
                'name'        => $request->name,
                'status'      => $request->status,
                'description' => $request->description ?? "",
                'guard_name'  => $request->guard_name,
                'shop_id'     => $request->resolveShopId(),
            ]);

            // 分配权限
            $this->syncPermissions($role, $request->permission_ids ?? []);

            return [[
                'target_id'  => $role->id,
                'new_values' => $this->roleSnapshot($role->fresh()),
            ]];
        });

        return ApiResponse::success([], '添加成功');
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(RoleRequest $request, string $id)
    {
        // 不允许使用保留名称
        if ($request->name === '超级管理员') {
            return ApiResponse::error('角色名称不能为「超级管理员」');
        }

        // 更新角色
        $role = Role::find($id);
        if (!$role) {
            return ApiResponse::error("数据不存在");
        }

        $this->transactionWithLog([
            'module'      => 'role',
            'action'      => 'update',
            'target_type' => 'role',
            'target_id'   => $role->id,
            'target_name' => $role->name ?? '',
            'description' => '更新角色',
        ], function () use ($role, $request) {
            // 更新前先记录旧数据快照（含权限）
            $oldValues = $this->roleSnapshot($role);

            $role->update([
                'name'        => $request->name,
                'status'      => $request->status,
                'description' => $request->description ?? "",
                'guard_name'  => $request->guard_name,
                'shop_id'     => $request->resolveShopId(),
            ]);

            // 分配权限
            $this->syncPermissions($role, $request->permission_ids ?? []);

            return [[
                'old_values' => $oldValues,
                // 重新查询并加载权限，保证变更后快照准确
                'new_values' => $this->roleSnapshot($role->fresh()),
            ]];
        });

        return ApiResponse::success([], '更新成功');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request)
    {
        // 系统端返回 null，商家端返回所属店铺 ID
        $shopId = $this->resolveShopId($request);

        $validated = $request->validate([
            'ids' => ['required', 'string'],
        ]);

        $ids = $this->parseIds($validated['ids']);
        if ($ids === []) {
            return ApiResponse::error('参数错误');
        }

        $this->transactionWithLog([
            'module'      => 'role',
            'action'      => 'destroy',
            'target_type' => 'role',
            'target_name' => implode(',', $ids),
            'description' => '删除角色',
        ], function () use ($ids, $shopId) {
            $roles = Role::with('permissions')->where('shop_id', $shopId)->whereIn('id', $ids)->get();
            $logs = [];

            foreach ($roles as $role) {
                // 先取删除前快照，再立即删除，避免额外一轮遍历
                $logs[] = [
                    'target_id'   => $role->id,
                    'target_name' => $role->name ?? '',
                    'old_values'  => $this->roleSnapshot($role),
                    'new_values'  => [],
                ];

                $role->delete();
            }

            return $logs;
        });

        return ApiResponse::success([], '删除成功');
    }

    /**
     * 编辑状态
     */
    public function updateStatus(Request $request, string $id)
    {
        // 系统端返回 null，商家端返回所属店铺 ID
        $shopId = $this->resolveShopId($request);

        // 更新角色状态
        $role = Role::where('shop_id', $shopId)->find($id);
        if (!$role) {
            return ApiResponse::error("数据不存在");
        }

        $this->transactionWithLog([
            'module'      => 'role',
            'action'      => 'updateStatus',
            'target_type' => 'role',
            'target_id'   => $role->id,
            'target_name' => $role->name ?? '',
            'description' => '更新角色状态',
        ], function () use ($role, $request) {
            $oldValues = ['status' => (int) $role->status];
            $role->update([
                'status' => $request->status,
            ]);

            return [[
                'old_values' => $oldValues,
                'new_values' => ['status' => (int) $role->status],
            ]];
        });

        return ApiResponse::success([], '更新成功');
    }

    /**
     * 角色日志快照（含已分配权限ID，不含权限明细）
     */
    private function roleSnapshot(Role $role): array
    {
        $role->load('permissions');

        return [
            'name'           => $role->name,
            'status'         => (int) $role->status,
            'description'    => $role->description,
            'guard_name'     => $role->guard_name,
            'shop_id'        => $role->shop_id,
            'permission_ids' => $role->permissions
                ->pluck('id')
                ->map(fn($id) => (int) $id)
                ->values()
                ->all(),
        ];
    }

    /**
     * 同步角色权限
     *
     * @param  array<int, mixed>  $permissionIds
     */
    private function syncPermissions(Role $role, array $permissionIds): void
    {
        if ($permissionIds === []) {
            $role->syncPermissions([]);

            return;
        }

        $role->syncPermissions(Permission::whereIn('id', $permissionIds)->get());
    }
}
