<?php

namespace App\Traits;

use App\Http\Resources\ShopAdminResource;
use App\Http\Resources\UserResource;
use Illuminate\Support\Collection;

trait OperatorResourceTrait
{
    /**
     * 将模型（或集合）转为数组，并按 shop_id 把操作人关联包装成对应资源
     * - shop_id 为空：平台数据，creator / updater 查 users 表，使用 UserResource
     * - shop_id 有值：商家数据，creator / updater 实际取 shopCreator / shopUpdater，使用 ShopAdminResource
     *
     * @param  iterable  $items
     * @param  array<int, string>  $relations
     */
    protected function withOperatorResources($items, array $relations = ['creator', 'updater']): Collection
    {
        return collect($items)->map(function ($item) use ($relations) {
            $arr = $item->toArray();
            // 通过 shop_id 区分操作人来源表
            $isShop = !empty($item->shop_id);

            foreach ($relations as $relation) {
                if ($isShop) {
                    // 商家商品：creator -> shopCreator, updater -> shopUpdater
                    $arr[$relation] = ShopAdminResource::nullable($item->{'shop' . ucfirst($relation)});
                } else {
                    // 平台商品：直接取 creator / updater
                    $arr[$relation] = UserResource::nullable($item->{$relation});
                }
            }

            return $arr;
        });
    }
}
