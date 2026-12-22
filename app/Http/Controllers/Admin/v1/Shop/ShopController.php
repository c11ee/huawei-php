<?php

namespace App\Http\Controllers\Admin\v1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Shop\Shop;
use App\Traits\RecordsOperationLog;
use Illuminate\Http\Request;

class ShopController extends Controller
{
    use RecordsOperationLog;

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

        return ApiResponse::success(array_merge(['id' => $shop->id], $this->shopSnapshot($shop)));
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
