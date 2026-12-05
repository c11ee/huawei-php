<?php

namespace App\Http\Controllers\Admin\v1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Http\Responses\ApiResponse;
use App\Models\Shop\ShopApply;
use Illuminate\Http\Request;

class ShopApplyController extends Controller
{
    /** 后台列表 */
    public function index(Request $request)
    {
        $limit = $request->input('limit', 10);
        $status = $request->input('status', 0);
        $keyword = $request->input('keyword', '');

        $query = ShopApply::query()
            ->where('status', $status)
            ->select([
                'id',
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

        $shopApply->makeHidden(['subject_code']);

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
            'audit_remark' => 'required|string|max:255',
        ]);

        $shopApply = ShopApply::find($validated['id']);
        if (!$shopApply) {
            return ApiResponse::error('申请不存在');
        }

        // 需要判断驳回时将 店铺还有店铺账号 禁用
        // 如果重复审核通过需提示, 数据已存在
        // 通过时, 需要在 店铺,店铺账号 增加一条数据

        $shopApply->update([
            'status'       => $validated['status'],
            'audit_remark' => $validated['audit_remark'],
            'auditor_id'   => $request->user()->id,
            'audited_at'   => now(),
        ]);

        $shopApply->save();

        if ($shopApply->status === 1) {
        }

        return ApiResponse::success($shopApply);
    }
}
