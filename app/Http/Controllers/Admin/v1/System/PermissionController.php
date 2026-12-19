<?php

namespace App\Http\Controllers\Admin\v1\System;

use App\Http\Controllers\Controller;
use App\Http\Requests\PermissionRequest;
use App\Http\Resources\PermissionResource;
use App\Http\Responses\ApiResponse;
use App\Traits\ModelDeleteTrait;
use App\Traits\RecordsOperationLog;
use App\Traits\TreeTrait;
use Illuminate\Http\Request;
use Spatie\Permission\Guard;
use Spatie\Permission\Models\Permission;

class PermissionController extends Controller
{
    use TreeTrait, ModelDeleteTrait, RecordsOperationLog;

    /** 系统端 guard_name，系统端管理员可查看并维护全部权限 */
    private const SYSTEM_GUARD = 'sanctum';

    /**
     * 权限列表
     */
    public function index(Request $request)
    {
        $query = Permission::query();
        $guardName =  $request->input('guard_name');
        if ($guardName) {
            $query->where('guard_name', $guardName);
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
        $permission = null;

        $this->transactionWithLog([
            'module'      => 'permissions',
            'action'      => 'create',
            'target_type' => 'permission',
            'description' => '添加权限',
        ], function () use ($request, &$permission) {
            $permission = Permission::create($this->toModelData($request->validated(), $request));

            return [[
                'target_id'   => $permission->id,
                'target_name' => $permission->label ?: $permission->name,
                'new_values'  => $this->permissionSnapshot($permission),
            ]];
        });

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

        $this->transactionWithLog([
            'module'      => 'permissions',
            'action'      => 'update',
            'target_type' => 'permission',
            'target_id'   => $permission->id,
            'target_name' => $permission->label ?: $permission->name,
            'description' => '更新权限',
        ], function () use ($permission, $request) {
            // 更新前先记录旧数据快照
            $oldValues = $this->permissionSnapshot($permission);

            $permission->update($this->toModelData($request->validated(), $request));

            return [[
                'old_values' => $oldValues,
                'new_values' => $this->permissionSnapshot($permission),
            ]];
        });

        return ApiResponse::success(new PermissionResource($permission), '更新成功');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request)
    {

        $validated = $request->validate([
            'ids' => ['required', 'integer'],
        ]);

        $ids = $this->parseIds($validated['ids']);
        if ($ids === []) {
            return ApiResponse::error('参数错误');
        }

        $idsToDelete = $this->collectIdsWithDescendants(Permission::class, $ids);

        $this->transactionWithLog([
            'module'      => 'permissions',
            'action'      => 'destroy',
            'target_type' => 'permission',
            'description' => '删除权限',
        ], function () use ($idsToDelete) {
            $permissions = Permission::whereIn('id', $idsToDelete)->get();
            $logs = [];

            foreach ($permissions as $permission) {
                $logs[] = [
                    'target_id'   => $permission->id,
                    'target_name' => $permission->label ?: $permission->name,
                    'old_values'  => $this->permissionSnapshot($permission),
                    'new_values'  => [],
                ];
            }

            Permission::destroy($idsToDelete);

            return $logs;
        });

        return ApiResponse::success([], '删除成功');
    }

    /**
     * 权限日志快照（只保留权限配置核心字段）
     */
    private function permissionSnapshot(Permission $permission): array
    {
        return [
            'name'        => $permission->name,
            'label'       => $permission->label,
            'path'        => $permission->path,
            'icon'        => $permission->icon,
            'type'        => $permission->type,
            'guard_name'  => $permission->guard_name,
            'sort'        => $permission->sort,
            'remark'      => $permission->remark,
            'parent_id'   => $permission->parent_id,
        ];
    }

    /**
     * 当前登录用户对应的 Spatie guard_name
     */
    private function currentGuardName(Request $request): string
    {
        $user = $request->user();

        return $user ? Guard::getDefaultName($user) : self::SYSTEM_GUARD;
    }

    /**
     * 请求参数 → 模型字段
     */
    private function toModelData(array $validated, Request $request): array
    {
        return [
            'name' => $validated['key'],
            'label' => $validated['name'],
            'path' => $validated['path'] ?? '',
            'icon' => $validated['icon'] ?? '',
            'type' => $validated['type'],
            // 归属端只由 guard_name 区分，未传时回退到当前登录端
            'guard_name' => $validated['guard_name'] ?? $this->currentGuardName($request),
            'sort' => $validated['sort'],
            'remark' => $validated['remark'] ?? '',
            'parent_id' => $validated['parent_id'] ?? 0,
        ];
    }
}
