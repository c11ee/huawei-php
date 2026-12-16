<?php

namespace App\Http\Controllers\Shop\v1\System;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Shop\ShopAdmin;
use App\Traits\BatchOperationTrait;
use Illuminate\Http\Request;

class UserController extends Controller
{
    use BatchOperationTrait;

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
        })->paginate(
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
        
    }

    /**
     * 编辑状态
     */
    public function updateStatus(Request $request)
    {
        return $this->batchUpdateStatus($request, ShopAdmin::class);
    }
}
