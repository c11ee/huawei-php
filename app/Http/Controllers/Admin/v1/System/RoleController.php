<?php

namespace App\Http\Controllers\Admin\v1\System;

use App\Http\Controllers\Controller;
use App\Http\Requests\RoleRequest;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RoleController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        // 预加载 permissions 关联关系
        $query = Role::query()->with('permissions');

        // 搜索（分组，避免 orWhere 破坏后续店铺过滤条件）
        if ($request->keyword) {
            $query->where(function ($q) use ($request) {
                $q->where('name', 'like', '%' . $request->keyword . '%')
                    ->orWhere('description', 'like', '%' . $request->keyword . '%');
            });
        }
        if ($request->shop_id) {
            $query->where('guard_name', 'shop')->where('shop_id', $request->shop_id);
        }else{
            $query->where('guard_name', 'sanctum');
        }

        $list = $query->paginate(
            $request->input('limit', 10),
        );

        $data = collect($list->items())->map(function ($item) {
            return [
                'id' => $item->id,
                'name' => $item->name,
                'status' => $item->status,
                'description' => $item->description,
                'user_count' => $item->users()->count(),
                // 权限ID列表
                'permission_ids' => $item->permissions->pluck('id'),
                'created_at' => $this->serializeDate($item->created_at),
                'updated_at' => $this->serializeDate($item->updated_at),
                'created_at_ts' => $item->created_at?->timestamp ?? 0,
                'updated_at_ts' => $item->updated_at?->timestamp ?? 0,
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
        // 创建角色
        $role = Role::create([
            'name' => $request->name,
            'status' => $request->status,
            'description' => $request->description ?? "",
            'guard_name' => $request->guard_name,
            'shop_id' => $request->shop_id,
        ]);

        // 分配权限
        $this->syncPermissions($role, $request->permission_ids ?? []);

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
        $role->update([
            'name' => $request->name,
            'status' => $request->status,
            'description' => $request->description ?? "",
            'guard_name' => $request->guard_name,
            'shop_id' => $request->shop_id,
        ]);

        // 分配权限
        $this->syncPermissions($role, $request->permission_ids ?? []);

        return ApiResponse::success([], '更新成功');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request)
    {
        $validated = $request->validate([
            'ids' => ['required', 'string'],
        ]);

        $ids = $this->parseIds($validated['ids']);
        if ($ids === []) {
            return ApiResponse::error('参数错误');
        }

        Role::whereIn('id', $ids)->each(fn(Role $role) => $role->delete());

        return ApiResponse::success([], '删除成功');
    }

    /**
     * 编辑状态
     */
    public function updateStatus(Request $request, string $id)
    {
        // 更新角色状态
        $role = Role::find($id);
        if (!$role) {
            return ApiResponse::error("数据不存在");
        }
        $role->update([
            'status' => $request->status,
        ]);

        return ApiResponse::success([], '更新成功');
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
