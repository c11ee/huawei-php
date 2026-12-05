<?php

namespace App\Traits;

use App\Models\Address\SysArea;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 
 * 行政区划关联及名称追加
 * 适用于包含 province_id / city_id / district_id / township_id 字段的模型
 * 序列化时追加 province_name / city_name / district_name / township_name，前端直接展示，无需再查 sys_area
 * 
 * @property int $province_id
 * @property int $city_id
 * @property int $district_id
 * @property int $township_id
 */
trait HasSysArea
{
    /**
     * Laravel 加载 trait 时自动调用，合并追加字段，不覆盖模型自身 $appends
     */
    public function initializeHasSysArea(): void
    {
        $this->appends = array_values(array_unique(array_merge($this->appends, [
            'province_name',
            'city_name',
            'district_name',
            'township_name',
        ])));
    }

    /**
     * 省份
     */
    public function province(): BelongsTo
    {
        return $this->belongsTo(SysArea::class, 'province_id');
    }

    /**
     * 城市
     */
    public function city(): BelongsTo
    {
        return $this->belongsTo(SysArea::class, 'city_id');
    }

    /**
     * 区县
     */
    public function district(): BelongsTo
    {
        return $this->belongsTo(SysArea::class, 'district_id');
    }

    /**
     * 乡镇/街道
     */
    public function township(): BelongsTo
    {
        return $this->belongsTo(SysArea::class, 'township_id');
    }

    public function getProvinceNameAttribute(): string
    {
        return $this->province?->name ?? '';
    }

    public function getCityNameAttribute(): string
    {
        return $this->city?->name ?? '';
    }

    public function getDistrictNameAttribute(): string
    {
        return $this->district?->name ?? '';
    }

    public function getTownshipNameAttribute(): string
    {
        // township_id 为 0 表示未匹配到街道，不再触发查询
        if (!$this->township_id) {
            return '';
        }

        return $this->township?->name ?? '';
    }
}
