<?php

namespace App\Http\Controllers\Shop\v1\System;

use App\Http\Controllers\Controller;
use App\Http\Resources\PermissionResource;
use App\Http\Responses\ApiResponse;
use App\Traits\ModelDeleteTrait;
use App\Traits\TreeTrait;
use Spatie\Permission\Models\Permission;

class PermissionController extends Controller
{
    use  TreeTrait, ModelDeleteTrait;

    /**
     * 权限列表 (只允许查看店铺权限)
     */
    public function index()
    {
        $query = Permission::query()->where('guard_name', 'shop');
        $permissions = $query->get();

        // 利用 Resource 过滤字段、格式化时间，并通过 resolve() 转为纯扁平数组
        $formattedList = PermissionResource::collection($permissions)->resolve();

        // 将格式化后的干净数组送入递归函数，构造树形数据
        $treeData = $this->buildTree($formattedList);

        // 完美返回
        return ApiResponse::success($treeData);
    }
}
