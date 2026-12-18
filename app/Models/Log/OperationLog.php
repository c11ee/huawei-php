<?php

namespace App\Models\Log;

use Illuminate\Database\Eloquent\Model;
use Override;

class OperationLog extends Model
{

    protected $table = 'operation_logs';

    // 日志表只有 created_at
    public $timestamps = false;

    protected $guarded = ['id'];

    #[Override]
    protected function casts(): array
    {
        return [
            // 字段名必须与表字段一致（复数），否则数组无法转 JSON 会报 Array to string conversion
            'old_values'  => 'array',
            'new_values'  => 'array',
            'status'      => 'integer',
            'duration_ms' => 'integer',
            'created_at'  => 'datetime:Y-m-d H:i:s',
        ];
    }
}
