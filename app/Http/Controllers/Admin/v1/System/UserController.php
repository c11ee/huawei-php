<?php

namespace App\Http\Controllers\Admin\v1\System;

use App\Http\Controllers\Controller;
use App\Http\Requests\UserRequest;
use App\Http\Resources\UserResource;
use App\Http\Responses\ApiResponse;
use App\Models\System\User;
use App\Traits\RecordsOperationLog;
use Illuminate\Http\Request;

class UserController extends Controller
{
    use RecordsOperationLog;

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        // 预加载 role 关联关系
        $query = User::query()->with('roles');

        // 搜索
        if ($request->keyword) {
            $query->where('name', 'like', '%' . $request->keyword . '%')
                ->orWhere('username', 'like', '%' . $request->keyword . '%');
        }

        $list = $query->paginate(
            $request->input('limit', 10),
        );

        return ApiResponse::success([
            'data' => UserResource::collection($list),
            'page' => $list->currentPage(),
            'total' => $list->total(),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(UserRequest $request)
    {
        $data = [
            'name' => $request->nickname,
            'username' => $request->username,
            'phone' => $request->phone ?? '',
            'email' => $request->email ?? '',
            'status' => $request->status,
            'password' => bcrypt($request->password),
            'avatar' => $request->avatar ?? '',
        ];

        $this->transactionWithLog([
            'module'      => 'user',
            'action'      => 'create',
            'target_type' => 'user',
            'target_name' => $request->username ?? '',
            'description' => '添加用户',
        ], function () use ($data, $request) {
            $roleIds = array_map('intval', explode(',', $request->role_ids));
            // 角色交给 spatie 的 syncRoles 写入，不再写旧 role_ids 字段
            $user = User::create($data);
            $user->syncRoles($roleIds);

            return [[
                'target_id'  => $user->id,
                'new_values' => $user->toArray(),
            ]];
        });

        return ApiResponse::success([], '添加成功');
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $user = User::with('roles')->find($id);

        if (!$user) {
            return ApiResponse::error('用户不存在', 404);
        }

        return ApiResponse::success(new UserResource($user));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UserRequest $request, string $id)
    {
        $user = User::with('roles')->find($id);

        if (!$user) {
            return ApiResponse::error('用户不存在');
        }

        // 内置管理员账号禁止被其他账号编辑，本人可在个人信息页修改自己
        if ($this->isProtectedAdmin($user) && $user->id !== $request->user()->id) {
            return ApiResponse::error('不允许编辑管理员账号');
        }

        $data = [
            'name' => $request->nickname,
            'username' => $request->username,
            'email' => $request->email ?? '',
            'phone' => $request->phone ?? "",
            'status' => $request->status,
            'role_ids' => $request->role_ids,
            'avatar' => $request->avatar ?? '',
        ];
        if ($request->password) {
            $data['password'] = bcrypt($request->password);
        }

        $this->transactionWithLog([
            'module'      => 'user',
            'action'      => 'update',
            'target_type' => 'user',
            'target_id'   => $user->id,
            'target_name' => $user->username ?? '',
            'description' => '更新用户',
        ], function () use ($user, $data, $request) {
            $oldValues = clone $user;

            $roleIds = array_map('intval', explode(',', $request->role_ids));
            // 角色交给 spatie 的 syncRoles 写入，不再写旧 role_ids 字段
            unset($data['role_ids']);
            $user->update($data);
            $user->syncRoles($roleIds);

            return [[
                'old_values'  => $oldValues->toArray(),
                // 重新加载角色, 保证 new_values 也含 roles, diff 才准确
                'new_values'  => $user->fresh()->load('roles')->toArray(),
            ]];
        });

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

        // 内置管理员账号禁止删除
        $hasAdmin = User::with('roles')->whereIn('id', $ids)->get()
            ->contains(fn (User $user) => $this->isProtectedAdmin($user));
        if ($hasAdmin) {
            return ApiResponse::error('不允许删除管理员账号');
        }

        // 批量删除失败时无法定位到单个用户，失败日志用 ID 串记录 target_name
        $this->transactionWithLog([
            'module'      => 'user',
            'action'      => 'destroy',
            'target_type' => 'user',
            'target_name' => implode(',', $ids),
            'description' => '删除用户',
        ], function () use ($ids) {
            // 删除前先查出用户, 用于记录删除日志 (删除后就查不到了)
            $users = User::with('roles')->whereIn('id', $ids)->get();

            $logs = [];
            foreach ($users as $user) {
                // 清理角色关联, 避免 model_has_roles 残留脏数据
                $user->syncRoles([]);

                // 每个用户一条删除日志，old_values 记录删除前快照
                $logs[] = [
                    'target_id'   => $user->id,
                    'target_name' => $user->username ?? '',
                    'old_values'  => $user->toArray(),
                    'new_values'  => [],
                ];
            }

            if ($users->isNotEmpty()) {
                User::destroy($users->pluck('id')->all());
            }

            return $logs;
        });

        return ApiResponse::success([], '删除成功');
    }

    /**
     * 是否为受保护的内置管理员账号（禁止被其他账号编辑、删除）
     */
    private function isProtectedAdmin(User $user): bool
    {
        return $user->username === 'admin' || $user->hasRole('超级管理员');
    }

    /**
     * 编辑状态
     */
    public function updateStatus(Request $request, string $id)
    {
        // 更新用户状态
        $user = User::find($id);
        if (!$user) {
            return ApiResponse::error("数据不存在");
        }

        $this->transactionWithLog([
            'module'      => 'user',
            'action'      => 'update',
            'target_type' => 'user',
            'target_id'   => $user->id,
            'target_name' => $user->username ?? '',
            'description' => '更新用户',
        ], function () use ($user, $request) {
            $oldValues = clone $user;
            $user->update([
                'status' => $request->status,
            ]);

            return [[
                'old_values' => $oldValues->toArray(),
                'new_values' => $user->toArray(),
            ]];
        });

        return ApiResponse::success([], '更新成功');
    }
}
