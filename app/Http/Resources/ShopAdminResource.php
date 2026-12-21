<?php

namespace App\Http\Resources;

use App\Models\Shop\ShopAdmin;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ShopAdminResource extends JsonResource
{
    /**
     * 关联商家账号为空时返回 null, 否则包装为资源
     */
    public static function nullable(?ShopAdmin $admin): ?self
    {
        return $admin ? new self($admin) : null;
    }

    /**
     * 商家操作人输出字段与平台 UserResource 的操作人字段保持一致
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'       => $this->id,
            'username' => $this->username,
            // shop_admin 表没有昵称字段，前端展示昵称时回退使用用户名
            'nickname' => $this->username,
            // shop_admin 表没有头像字段，返回空字符串由前端展示默认占位
            'avatar'   => '',
        ];
    }
}
