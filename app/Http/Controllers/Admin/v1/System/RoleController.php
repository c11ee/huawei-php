<?php

namespace App\Http\Controllers\Admin\v1\System;

use App\Http\Controllers\Controller;
use App\Http\Requests\RoleRequest;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\Request;
use Spatie\Permission\Guard;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RoleController extends Controller
{

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        // 角色按归属端隔离：管理员看到系统角色，商家看到店铺角色
        $guardName = $this->currentGuardName($request);

        // 预加载 permissions 关联关系
        $query = Role::query()->with('permissions')->where('guard_name', $guardName);

        // 搜索
        if ($request->keyword) {
            $query->where('name', 'like', '%' . $request->keyword . '%')
                ->orWhere('description', 'like', '%' . $request->keyword . '%');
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
        $guardName = $this->currentGuardName($request);

        // 创建角色
        $role = Role::create([
            'name' => $request->name,
            'status' => $request->status,
            'description' => $request->description,
            'guard_name' => $guardName,
        ]);

        // 分配权限
        $this->syncPermissions($role, $request->permission_ids ?? [], $guardName);

        return ApiResponse::success([], '添加成功');
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        // 不允许使用保留名称
        if ($request->name === '超级管理员') {
            return ApiResponse::error('角色名称不能为「超级管理员」');
        }

        $guardName = $this->currentGuardName($request);

        // 更新角色
        $role = Role::where('guard_name', $guardName)->find($id);
        if (!$role) {
            return ApiResponse::error("数据不存在");
        }
        $role->update([
            'name' => $request->name,
            'status' => $request->status,
            'description' => $request->description,
        ]);

        // 分配权限
        $this->syncPermissions($role, $request->permission_ids ?? [], $guardName);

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

        $guardName = $this->currentGuardName($request);

        $ids = $this->parseIds($validated['ids']);
        if ($ids === []) {
            return ApiResponse::error('参数错误');
        }

        // 只允许删除当前归属端的角色
        Role::where('guard_name', $guardName)->whereIn('id', $ids)->each(fn(Role $role) => $role->delete());

        return ApiResponse::success([], '删除成功');
    }

    /**
     * 编辑状态
     */
    public function updateStatus(Request $request, string $id)
    {
        $guardName = $this->currentGuardName($request);

        // 更新角色状态
        $role = Role::where('guard_name', $guardName)->find($id);
        if (!$role) {
            return ApiResponse::error("数据不存在");
        }
        $role->update([
            'status' => $request->status,
        ]);

        return ApiResponse::success([], '更新成功');
    }

    /**
     * 当前登录用户所属归属端的 guard_name
     */
    private function currentGuardName(Request $request): string
    {
        $user = $request->user();

        return $user ? Guard::getDefaultName($user) : 'sanctum';
    }

    /**
     * 同步角色权限，只接受与角色同归属端的权限
     *
     * @param  array<int, mixed>  $permissionIds
     */
    private function syncPermissions(Role $role, array $permissionIds, string $guardName): void
    {
        if ($permissionIds === []) {
            $role->syncPermissions([]);

            return;
        }

        $permissions = Permission::where('guard_name', $guardName)
            ->whereIn('id', $permissionIds)
            ->get();

        $role->syncPermissions($permissions);
    }
}
