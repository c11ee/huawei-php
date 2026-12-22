<?php

namespace App\Models\Shop;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Traits\HasRoles;
use Illuminate\Foundation\Auth\User as Authenticatable;

class ShopAdmin extends Authenticatable
{
    use HasApiTokens, HasRoles;

    protected $table = 'shop_admin';
    protected $guarded = [];

    /** 可批量赋值的字段 */
    protected $fillable = [
        'parent_id',
        'role_id',
        'username',
        'status',
        'password',
        'contact_phone',
    ];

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

    /** 所属主账号（仅子账号有值） */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(ShopAdmin::class, 'parent_id');
    }

    /** 获取账号归属的店铺：主账号取自身店铺，子账号取主账号的店铺 */
    public function resolveShop(): ?Shop
    {
        return $this->parent_id === null
            ? $this->shop
            : $this->parent?->shop;
    }

    /** 获取账号归属的店铺 ID（主账号取自身店铺，子账号取主账号的店铺） */
    public function resolveShopId(): ?int
    {
        return $this->resolveShop()?->id;
    }

    /** 关联的入驻申请 */
    public function apply(): BelongsTo
    {
        return $this->belongsTo(ShopApply::class, 'apply_id');
    }

    /** 关联的角色（员工所属角色，主账号 role_id 为 0 时为空） */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }
}
