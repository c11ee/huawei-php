<?php

namespace App\Http\Controllers\Admin\v1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Http\Responses\ApiResponse;
use App\Models\Shop\ShopApply;
use App\Traits\RecordsOperationLog;
use Illuminate\Http\Request;

class ShopApplyController extends Controller
{
    use RecordsOperationLog;
    /** 店铺申请列表 */
    public function index(Request $request)
    {
        $limit = $request->input('limit', 10);
        // 不传 status 表示查询全部状态
        $status = $request->input('status');
        $keyword = $request->input('keyword', '');

        $query = ShopApply::query()
            ->when($status !== null && $status !== '', fn($query) => $query->where('status', (int) $status))
            ->select([
                'id',
                'shop_id',
                'subject_type',
                'shop_name',
                'contact_phone',
                'apply_no',
                'user_id',
                'status',
                'auditor_id',
                'audit_remark',
                'audited_at',
                'created_at',
                'updated_at'
            ]);

        if ($keyword) {
            $query->where('shop_name', 'like', "%{$keyword}%")
                ->orWhere('contact_phone', 'like', "%{$keyword}%")
                ->orWhere('audit_remark', 'like', "%{$keyword}%");
        }

        // 分页
        $shopApplies = $query->with('auditor')->paginate($limit);

        // 处理每条记录: 隐藏 append 的地区字段, 返回审核人信息
        $shopApplies->through(function ($item) {
            $item->makeHidden([
                'city',
                'city_name',
                'district',
                'district_name',
                'province',
                'province_name',
                'township_name'
            ]);

            $arr = $item->toArray();
            $arr['auditor'] = UserResource::nullable($item->auditor);

            return $arr;
        });

        return ApiResponse::success([
            'data'  => $shopApplies->items(),
            'page'  => $shopApplies->currentPage(),
            'total' => $shopApplies->total(),
        ]);
    }

    /** 店铺详情 */
    public function show(int $id)
    {
        $shopApply = ShopApply::with([
            'province:id,name',
            'city:id,name',
            'district:id,name',
            'township:id,name',
            'auditor'
        ])->find($id);

        if (!$shopApply) {
            return ApiResponse::error('申请不存在');
        }

        // 主体哈希仅用于服务端去重, 不返回给客户端
        $shopApply->makeHidden(['subject_code', 'id_card_no_hash']);

        // 解密
        $shopApply->real_name = decrypt($shopApply->real_name);
        $shopApply->id_card_no = decrypt($shopApply->id_card_no);
        $shopApply->credit_code = $shopApply->credit_code ? decrypt($shopApply->credit_code) : null;

        $data = $shopApply->toArray();
        $data['auditor'] = UserResource::nullable($shopApply->auditor);

        return ApiResponse::success($data);
    }

    /** 后台审核申请 */
    public function audit(Request $request)
    {
        $validated = $request->validate([
            'id'           => 'required|integer',
            'status'       => 'required|integer|in:1,2',
            'audit_remark' => 'nullable|string|max:255',
        ]);

        // 驳回必须填写审核备注，通过时可留空
        if ((int) $validated['status'] === 2 && trim((string) ($validated['audit_remark'] ?? '')) === '') {
            return ApiResponse::error('驳回时请填写审核备注');
        }

        $shopApply = ShopApply::find($validated['id']);
        if (!$shopApply) {
            return ApiResponse::error('申请不存在');
        }

        $this->transactionWithLog([
            'module'      => 'shop',
            'action'      => 'audit',
            'target_type' => 'shop_apply',
            'target_id'   => $shopApply->id,
            'target_name' => $shopApply->shop_name ?? '',
            'description' => (int) $validated['status'] === 1 ? '审核通过店铺申请' : '驳回店铺申请',
        ], function () use ($shopApply, $validated, $request) {
            // 只记录审核相关字段，避免把加密证件信息写入日志
            $oldValues = [
                'status'       => (int) $shopApply->status,
                'audit_remark' => $shopApply->audit_remark ?? '',
                'auditor_id'   => $shopApply->auditor_id,
            ];

            $shopApply->update([
                'status'       => $validated['status'],
                'audit_remark' => $validated['audit_remark'] ?? '',
                'auditor_id'   => $request->user()->id,
                'audited_at'   => now(),
            ]);

            $shopApply->save();

            return [[
                'old_values' => $oldValues,
                'new_values' => [
                    'status'       => (int) $shopApply->status,
                    'audit_remark' => $shopApply->audit_remark ?? '',
                    'auditor_id'   => $shopApply->auditor_id,
                ],
            ]];
        });

        return ApiResponse::success($shopApply);
    }
}
