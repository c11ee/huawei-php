<?php

namespace App\Http\Controllers\Admin\v1\System;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Log\OperationLog;
use Illuminate\Http\Request;

class OperationLogController extends Controller
{
    public function index(Request $request)
    {
        // 系统端返回 null，商家端返回所属店铺 ID（管理端与商家端复用同一控制器）
        $shopId = $this->resolveShopId($request);

        $query = OperationLog::query();

        // 商家端仅查询本店铺的操作日志，系统端不过滤
        if ($shopId !== null) {
            $query->where('shop_id', $shopId);
        }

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

        $query->orderBy('id', 'desc');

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
