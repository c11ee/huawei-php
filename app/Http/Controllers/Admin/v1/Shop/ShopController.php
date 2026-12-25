<?php

namespace App\Http\Controllers\Admin\v1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Shop\Shop;
use App\Traits\RecordsOperationLog;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ShopController extends Controller
{
    use RecordsOperationLog;

    /**
     * 店铺列表 (管理人员查看)
     */
    public function index(Request $request)
    {
        $limit      = $request->input('limit', 10);
        $keyword    = $request->input('keyword', '');

        $query = Shop::query()->with(['province:id,name', 'city:id,name', 'district:id,name', 'township:id,name']);

        // 地区筛选：省市区街道各传各的 ID（sys_area.id），传哪级按哪级精确匹配；
        // township_id 传 0 表示未匹配街道，不参与筛选
        foreach (['province_id', 'city_id', 'district_id', 'township_id'] as $field) {
            $value = $request->input($field);
            if ($value !== null && $value !== '' && (int) $value > 0) {
                $query->where($field, (int) $value);
            }
        }

        if ($keyword) {
            $query->where(function ($query) use ($keyword) {
                // 用闭包包住 OR 条件，避免跟外部其他筛选条件混在一起导致优先级出错
                $query->where('shop_name', 'like', "%{$keyword}%")
                    ->orWhere('shop_intro', 'like', "%{$keyword}%");
            });
        }
        $data = $query->paginate($limit);

        return ApiResponse::success([
            'data'  => $data->items(),
            'page'  => $data->currentPage(),
            'total' => $data->total(),
        ]);
    }

    /** 编辑店铺状态：0=禁用 1=正常 2=封禁（封禁必须填写原因） */
    public function updateStatus(Request $request)
    {
        $validated = $request->validate([
            'ids'        => 'required|string',
            'status'     => ['required', 'integer', Rule::in([0, 1, 2])],
            'ban_reason' => 'nullable|string|max:255',
        ], [
            'ids.required'    => 'ID不能为空',
            'status.required' => '状态不能为空',
            'status.integer'  => '状态必须为整数',
            'status.in'       => '状态只能为0、1或2',
            'ban_reason.max'  => '封禁原因不能超过255个字符',
        ]);

        $status = (int) $validated['status'];
        $banReason = trim((string) ($validated['ban_reason'] ?? ''));
        // 封禁必须填写原因，其余状态不需要
        if ($status === 2 && $banReason === '') {
            return ApiResponse::error('封禁时请填写封禁原因');
        }

        $ids = $this->parseIds($validated['ids']);
        if ($ids === []) {
            return ApiResponse::error('参数错误');
        }

        // 封禁时记录封禁时间与操作人；其他状态清空封禁信息
        $data = $status === 2
            ? [
                'status'     => 2,
                'ban_reason' => $banReason,
                'banned_at'  => now(),
                'banned_by'  => $request->user()?->id,
            ]
            : [
                'status'     => $status,
                'ban_reason' => null,
                'banned_at'  => null,
                'banned_by'  => null,
            ];

        $updated = 0;
        $unchanged = false;

        $this->transactionWithLog([
            'module'      => 'shop',
            'action'      => 'updateStatus',
            'target_type' => 'shop',
            'target_name' => implode(',', $ids),
            'description' => '更新店铺状态',
        ], function () use ($ids, $data, &$updated, &$unchanged) {
            // 更新前记录每条旧数据，用于生成变更前后差异
            $oldShops = Shop::whereIn('id', $ids)
                ->get(['id', 'status', 'ban_reason'])
                ->keyBy('id');

            // 店铺都不存在时保持 $updated=0，由外层返回「更新失败」
            if ($oldShops->isEmpty()) {
                return [];
            }

            // 只处理状态真正发生变化的记录：避免未变化行进日志，也让影响行数只统计变更行
            $changedShops = $oldShops->filter(
                fn(Shop $shop) => (int) $shop->status !== $data['status']
            );
            // 店铺都存在但状态已是目标值：幂等成功，不更新也不写日志
            if ($changedShops->isEmpty()) {
                $unchanged = true;

                return [];
            }

            $updated = Shop::whereIn('id', $changedShops->keys()->all())->update($data);
            if ($updated === 0) {
                return [];
            }

            $logs = [];
            foreach ($changedShops as $id => $oldShop) {
                $newShop = Shop::query()->find($id);
                if (!$newShop) {
                    continue;
                }

                $logs[] = [
                    'target_id'   => $id,
                    'target_name' => $newShop->shop_name ?? '',
                    'old_values'  => ['status' => (int) $oldShop->status, 'ban_reason' => $oldShop->ban_reason],
                    'new_values'  => ['status' => (int) $newShop->status, 'ban_reason' => $newShop->ban_reason],
                ];
            }

            return $logs;
        });

        if ($updated === 0 && !$unchanged) {
            return ApiResponse::error('更新失败');
        }

        return ApiResponse::success([], '更新成功');
    }

    /**
     * 查看当前登录账号所属店铺信息
     */
    public function show(Request $request)
    {
        $shopId = $this->resolveShopId($request);
        $shop = $shopId ? Shop::query()->where('id', $shopId)->first() : null;
        if (!$shop) {
            return ApiResponse::error('店铺不存在');
        }

        $shop->makeHidden(['banned_by', 'city', 'district', 'province', 'township']);

        return ApiResponse::success($shop);
    }

    /**
     * 编辑店铺信息
     */
    public function update(Request $request)
    {
        $shopId = $this->resolveShopId($request);
        $shop = Shop::query()->where('id', $shopId)->first();
        if (!$shop) {
            return ApiResponse::error('店铺不存在');
        }
        // 克隆一份旧数据快照，避免后续 refresh 覆盖旧值导致操作日志新旧数据相同
        $oldShop = $shop->replicate();

        $validated = $request->validate([
            'shop_name'        => 'required|string|max:128',
            'province_id'      => 'required|integer|min:1',
            'city_id'          => 'required|integer|min:1',
            'district_id'      => 'required|integer|min:1',
            'township_id'      => 'required|integer|min:0',
            'address'          => 'required|string|max:255',
            'contact_phone'    => ['required', 'size:11', 'regex:/^1[3-9]\d{9}$/'],
            'shop_intro'       => 'required|string|max:255',
            'shop_logo'        => 'required|string|max:255',
        ]);

        $this->transactionWithLog([
            'module'      => 'shop',
            'action'      => 'update',
            'target_type' => 'shop',
            'target_name' => $validated['shop_name'],
            'description' => '编辑店铺信息',
        ], function () use ($validated, &$shop, $shopId, $oldShop) {
            Shop::query()->where('id', $shopId)->update([
                'shop_name'     => $validated['shop_name'],
                'shop_intro'    => $validated['shop_intro'],
                'shop_logo'     => $validated['shop_logo'],
                'province_id'   => $validated['province_id'],
                'city_id'       => $validated['city_id'],
                'district_id'   => $validated['district_id'],
                'township_id'   => $validated['township_id'],
                'address'       => $validated['address'],
                'contact_phone' => $validated['contact_phone'],
            ]);
            $shop->refresh();

            return [[
                'old_values' => $this->shopSnapshot($oldShop),
                'target_id'  => $shopId,
                'new_values' => $this->shopSnapshot($shop),
            ]];
        });

        return ApiResponse::success($shop);
    }

    private function shopSnapshot(Shop $shop): array
    {
        return [
            'shop_name'     => $shop->shop_name,
            'shop_intro'    => $shop->shop_intro,
            'shop_logo'     => $shop->shop_logo,
            'province_id'   => (int) $shop->province_id,
            'city_id'       => (int) $shop->city_id,
            'district_id'   => (int) $shop->district_id,
            'township_id'   => (int) $shop->township_id,
            'address'       => $shop->address,
            'contact_phone' => $shop->contact_phone,
        ];
    }
}
