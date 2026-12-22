<?php

namespace App\Http\Controllers;

use App\Models\Shop\ShopAdmin;
use DateTimeInterface;
use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * 获取当前登录账号归属的店铺 ID
     * 系统端（Sanctum User）返回 null，商家端（ShopAdmin）返回所属店铺 ID
     */
    protected function resolveShopId(Request $request): ?int
    {
        $user = $request->user();

        return $user instanceof ShopAdmin ? $user->resolveShopId() : null;
    }

    /**
     * 序列化日期
     */
    protected function serializeDate(DateTimeInterface $date): string
    {
        return $date->format('Y-m-d H:i:s');
    }

    /**
     * 解析逗号分隔的 ID 字符串, 过滤非正整数并去重
     */
    protected function parseIds(string|int|null $ids): array
    {
        if ($ids === null || $ids === '') {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map('intval', explode(',', (string) $ids)),
            fn($v) => $v > 0
        )));
    }
}
