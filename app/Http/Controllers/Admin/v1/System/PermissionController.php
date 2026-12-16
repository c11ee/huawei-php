<?php

namespace App\Http\Controllers\Admin\v1\System;

use App\Http\Controllers\Controller;
use App\Http\Requests\PermissionRequest;
use App\Http\Resources\PermissionResource;
use App\Http\Responses\ApiResponse;
use App\Traits\ModelDeleteTrait;
use App\Traits\TreeTrait;
use Illuminate\Http\Request;
use Spatie\Permission\Guard;
use Spatie\Permission\Models\Permission;

class PermissionController extends Controller
{
    use  TreeTrait, ModelDeleteTrait;

    /**
     * 权限列表
     *
     * 系统端管理员可查看全部权限（系统端 + 店铺端），店铺端仅查看店铺权限
     */
    public function index(Request $request)
    {
        $permissionType = $this->currentPermissionType($request);

        // 系统端可查看全部权限（含手动维护的店铺权限）；店铺端仅查看本端
        $query = Permission::query();
        if ($permissionType !== 0) {
            $query->where('permission_type', $permissionType);
        }
        $permissions = $query->get();

        // 利用 Resource 过滤字段、格式化时间，并通过 resolve() 转为纯扁平数组
        $formattedList = PermissionResource::collection($permissions)->resolve();

        // 将格式化后的干净数组送入递归函数，构造树形数据
        $treeData = $this->buildTree($formattedList);

        // 完美返回
        return ApiResponse::success($treeData);
    }

    /**
     * 创建权限
     */
    public function store(PermissionRequest $request)
    {
        $permission = Permission::create($this->toModelData($request->validated(), $request));
        return ApiResponse::success(new PermissionResource($permission), '添加成功');
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(PermissionRequest $request, string $id)
    {
        $permission = Permission::find($id);
        if (!$permission) {
            return ApiResponse::error("数据不存在");
        }
        $permission->update($this->toModelData($request->validated(), $request));
        return ApiResponse::success(new PermissionResource($permission), '更新成功');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request)
    {
        // 店铺端不支持手动删除权限，统一由系统端管理员维护
        if ($this->currentPermissionType($request) !== 0) {
            return ApiResponse::error('店铺端不支持手动删除权限');
        }

        $validated = $request->validate([
            'ids' => ['required', 'integer'],
        ]);

        $ids = $this->parseIds($validated['ids']);
        if ($ids === []) {
            return ApiResponse::error('参数错误');
        }

        $idsToDelete = $this->collectIdsWithDescendants(Permission::class, $ids);

        Permission::destroy($idsToDelete);
        return ApiResponse::success([], '删除成功');
    }

    /**
     * 当前登录用户所属的归属端：0=系统权限 1=店铺权限
     */
    private function currentPermissionType(Request $request): int
    {
        return $this->permissionTypeByGuard($this->currentGuardName($request));
    }

    /**
     * 当前登录用户对应的 Spatie guard_name
     */
    private function currentGuardName(Request $request): string
    {
        $user = $request->user();

        return $user ? Guard::getDefaultName($user) : 'sanctum';
    }

    /**
     * guard_name → 归属端 permission_type
     */
    private function permissionTypeByGuard(string $guardName): int
    {
        foreach ((array) config('permission_sync.ends', []) as $end) {
            if (($end['guard_name'] ?? null) === $guardName) {
                return (int) $end['permission_type'];
            }
        }

        return 0;
    }

    /**
     * 请求参数 → 模型字段
     */
    private function toModelData(array $validated, Request $request): array
    {
        // 归属端优先取表单选择，未传时回退到当前登录端
        $permissionType = (int) ($validated['permission_type'] ?? $this->currentPermissionType($request));

        return [
            'name' => $validated['key'],
            'label' => $validated['name'],
            'path' => $validated['path'] ?? '',
            'icon' => $validated['icon'] ?? '',
            'type' => $validated['type'],
            'permission_type' => $permissionType,
            'guard_name' => $this->guardNameByPermissionType($permissionType),
            'sort' => $validated['sort'],
            'remark' => $validated['remark'] ?? '',
            'parent_id' => $validated['parent_id'] ?? 0,
        ];
    }

    /**
     * 归属端 → Spatie guard_name
     */
    private function guardNameByPermissionType(int $permissionType): string
    {
        foreach ((array) config('permission_sync.ends', []) as $end) {
            if ((int) ($end['permission_type'] ?? -1) === $permissionType) {
                return (string) $end['guard_name'];
            }
        }

        return 'sanctum';
    }
}
