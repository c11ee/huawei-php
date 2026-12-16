<?php

namespace App\Models\Shop;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;
use Illuminate\Foundation\Auth\User as Authenticatable;

class ShopAdmin extends Authenticatable
{
    use HasApiTokens, HasRoles;

    protected $table = 'shop_admin';
    protected $guarded = [];

    protected $hidden = [
        'password',
        'subject_code',
    ];

    protected $casts = [
        'created_at' => 'datetime:Y-m-d H:i:s',
        'updated_at' => 'datetime:Y-m-d H:i:s',
    ];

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
