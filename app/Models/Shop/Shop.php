<?php

namespace App\Models\Shop;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Shop extends Model
{
    protected $table = 'shop';

    protected $guarded = [];

    /** 所属店铺账号 */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(ShopAdmin::class, 'shop_admin_id');
    }
}
