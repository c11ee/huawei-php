<?php

namespace App\Models\Shop;

use App\Models\BaseModel;
use App\Traits\HasSysArea;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Shop extends BaseModel
{
    use HasSysArea;

    protected $table = 'shop';

    protected $guarded = [];

    /** 所属店铺账号 */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(ShopAdmin::class, 'shop_admin_id');
    }
}
