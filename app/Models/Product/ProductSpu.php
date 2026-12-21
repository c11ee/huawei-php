<?php

namespace App\Models\Product;

use App\Models\BaseModel;
use App\Models\Shop\ShopAdmin;
use App\Models\System\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProductSpu extends BaseModel
{
    use SoftDeletes;

    protected $table = 'product_spu';
    protected $guarded = [];

    /**
     * 隐藏商家操作人关联
     * 统一由 OperatorResourceTrait 按 shop_id 映射为 creator / updater 输出，避免重复字段暴露
     */
    protected $hidden = [
        'shopCreator',
        'shopUpdater',
    ];

    protected $casts = [
        'slider_images'          => 'array',
        'default_sku_sale_price' => 'decimal:2',
        'min_sale_price'         => 'decimal:2',
        'max_sale_price'         => 'decimal:2',
        'audited_at'             => 'datetime:Y-m-d H:i:s',
    ];

    public function brand(): BelongsTo
    {
        return $this->belongsTo(ProductBrand::class, 'brand_id');
    }

    public function skus(): HasMany
    {
        return $this->hasMany(ProductSku::class, 'spu_id')->orderBy('sort');
    }

    public function specs(): HasMany
    {
        return $this->hasMany(ProductSpec::class, 'spu_id')->with('values')->orderBy('sort');
    }

    public function detail(): HasOne
    {
        return $this->hasOne(ProductDetail::class, 'owner_id')->where('owner_type', 'spu');
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(
            ProductCategory::class,
            'product_spu_category',
            'spu_id',
            'category_id'
        );
    }

    /**
     * 审核人
     */
    public function auditor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'auditor_id');
    }

    /**
     * 创建人（平台商品）
     *
     * 注意：不要在关系方法内用 $this->shop_id 判断来源表，
     * with('creator') 预加载时 Eloquent 用空模型实例调用本方法，$this->shop_id 恒为 null。
     * 商家商品统一走 shopCreator，最终由 OperatorResourceTrait 按 shop_id 选择输出。
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * 更新人（平台商品）
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * 创建人（商家商品，shop_id 有值时使用）
     */
    public function shopCreator(): BelongsTo
    {
        return $this->belongsTo(ShopAdmin::class, 'created_by');
    }

    /**
     * 更新人（商家商品，shop_id 有值时使用）
     */
    public function shopUpdater(): BelongsTo
    {
        return $this->belongsTo(ShopAdmin::class, 'updated_by');
    }
}
