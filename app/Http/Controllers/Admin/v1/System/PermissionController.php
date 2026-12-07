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
     * 归属端由当前登录用户决定：管理员看到系统权限，商家看到店铺权限
     */
    public function index(Request $request)
    {
        $permissionType = $this->currentPermissionType($request);

        $permissions = Permission::where('permission_type', $permissionType)->get();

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
        // 店铺权限由路由同步命令生成，不允许手工新增
        if ($this->currentPermissionType($request) !== 0) {
            return ApiResponse::error('店铺权限由路由同步生成，不支持手动新增');
        }

        $permission = Permission::create($this->toModelData($request->validated()));
        return ApiResponse::success(new PermissionResource($permission), '添加成功');
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(PermissionRequest $request, string $id)
    {
        // 店铺权限由路由同步命令生成，不允许手工修改
        if ($this->currentPermissionType($request) !== 0) {
            return ApiResponse::error('店铺权限由路由同步生成，不支持手动修改');
        }

        $permission = Permission::find($id);
        if (!$permission) {
            return ApiResponse::error("数据不存在");
        }
        $permission->update($this->toModelData($request->validated()));
        return ApiResponse::success(new PermissionResource($permission), '更新成功');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request)
    {
        // 店铺权限由路由同步命令生成，不允许手工删除
        if ($this->currentPermissionType($request) !== 0) {
            return ApiResponse::error('店铺权限由路由同步生成，不支持手动删除');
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
        $user = $request->user();
        $guardName = $user ? Guard::getDefaultName($user) : 'sanctum';

        return $this->permissionTypeByGuard($guardName);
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
    private function toModelData(array $validated): array
    {
        return [
            'name' => $validated['key'],
            'label' => $validated['name'],
            'path' => $validated['path'] ?? '',
            'icon' => $validated['icon'] ?? '',
            'type' => $validated['type'],
            // 管理端手工维护的权限固定为系统端
            'permission_type' => 0,
            'guard_name' => 'sanctum',
            'sort' => $validated['sort'],
            'remark' => $validated['remark'] ?? '',
            'parent_id' => $validated['parent_id'] ?? 0,
        ];
    }
}
