<?php

namespace App\Models\Shop;

use App\Models\BaseModel;
use App\Models\System\User;
use App\Traits\HasSysArea;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShopApply extends BaseModel
{
    use HasSysArea;

    protected $table = 'shop_apply';

    protected $guarded = [];
    
    /** 审核管理员 */
    public function auditor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'auditor_id');
    }
}
