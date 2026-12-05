<?php

namespace App\Models\Address;

use App\Models\BaseModel;
use App\Traits\HasSysArea;

class AppAddress extends BaseModel
{
    use HasSysArea;

    protected $table = 'app_address';

    protected $guarded = [];

    protected $appends = [
        'created_at_ts',
        'updated_at_ts',
    ];
}
