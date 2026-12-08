<?php

namespace App\Models\Shop;

use App\Models\BaseModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class ShopAdmin extends BaseModel
{
    use HasApiTokens, HasRoles;

    protected $table = 'shop_admin';
    protected $guarded = [];

    // 商家端归属，权限 guard_name 与之对应
    protected $guard_name = 'shop';

    protected $hidden = [
        'password',
        'subject_code',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
        ];
    }

    public function shop(): HasOne
    {
        // shop 表通过 shop_admin_id 反向关联，shop_admin 表没有 shop_id 字段
        return $this->hasOne(Shop::class, 'shop_admin_id');
    }

    /** 关联的入驻申请 */
    public function apply(): BelongsTo
    {
        return $this->belongsTo(ShopApply::class, 'apply_id');
    }
}
