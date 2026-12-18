<?php

namespace App\Http\Controllers\Shop\v1\System;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Log\OperationLog;
use App\Models\Shop\ShopAdmin;
use Illuminate\Http\Request;

class OperationLogController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        // 日志表的 shop_id 是店铺ID（shop.id），通过模型方法兼容主账号/子账号
        $shopId = $user instanceof ShopAdmin ? $user->resolveShop()?->id : null;

        // 仅查询本店铺的操作日志，查不到店铺时用 0 兜底返回空列表
        $query = OperationLog::query()->where('shop_id', $shopId ?? 0);

        $keyword = $request->input('keyword', '');
        $module = $request->input('module');
        $action = $request->input('action');
        $operator_id = $request->input('operator_id');
        // 时间范围
        $created_at = $request->input('created_at', []);
        $status = $request->input('status');

        // 搜索
        if ($keyword) {
            $query->where(function ($q) use ($keyword) {
                $q->where('operator_name', 'like', '%' . $keyword . '%')
                    ->orWhere('target_name', 'like', '%' . $keyword . '%')
                    ->orWhere('description', 'like', '%' . $keyword . '%');
            });
        }
        if ($module) {
            $query->where('module', $module);
        }
        if ($action) {
            $query->where('action', $action);
        }
        if ($operator_id) {
            $query->where('operator_id', $operator_id);
        }

        // 时间范围：仅当为 [开始, 结束] 两元素数组时生效
        if (is_array($created_at) && count($created_at) === 2) {
            $query->whereBetween('created_at', $created_at);
        }

        if ($status !== null && $status !== '') {
            $query->where('status', $status);
        }

        $list = $query->paginate(
            $request->input('limit', 10),
        );

        return ApiResponse::success([
            'data' => $list->items(),
            'page' => $list->currentPage(),
            'total' => $list->total(),
        ]);
    }
}
