<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('product_spu', function (Blueprint $table) {
            $table->comment('产品SPU表');

            $table->id();
            $table->string('spu_code', 64)->comment('SPU编码');
            $table->foreignId('shop_id')->constrained('shop')->nullable()->comment('店铺ID');
            $table->string('product_name', 128)->comment('产品名称');
            $table->string('product_short_name', 128)->comment('产品简短名称');
            $table->string('product_description', 255)->nullable()->comment('产品描述');
            $table->bigInteger('brand_id')->comment('品牌ID');
            $table->json('slider_images')->nullable()->comment('轮播图');
            $table->string('video_url', 255)->nullable()->comment('视频URL');
            $table->string('video_cover_url', 255)->nullable()->comment('视频封面URL');
            $table->integer('spec_template_id')->comment('规格模板ID');
            $table->bigInteger('default_sku_id')->comment('默认SKU ID');
            $table->decimal('default_sku_sale_price', 12, 2)->comment('默认SKU销售价格');
            $table->integer('default_sku_stock')->comment('默认SKU库存');
            $table->string('default_sku_image_url', 255)->nullable()->comment('默认SKU主图');
            $table->decimal('min_sale_price', 12, 2)->comment('最小销售价格');
            $table->decimal('max_sale_price', 12, 2)->comment('最大销售价格');
            $table->integer('total_stock')->comment('总库存');
            $table->bigInteger('total_sales')->default(0)->comment('总销量');
            $table->tinyInteger('status')->default(0)->comment('状态 0: 草稿 1: 上架 2: 下架');
            $table->tinyInteger('audit_status')->default(0)->comment('审核状态 0: 待审核 1: 审核通过 2: 审核拒绝 3: 撤销审核');
            $table->string('audit_remark', 255)->default('')->comment('审核备注');
            $table->unsignedBigInteger('auditor_id')->nullable()->comment('审核管理员ID');
            $table->timestamp('audited_at')->nullable()->comment('审核时间');
            $table->integer('sort')->default(0)->comment('排序');
            $table->bigInteger('created_by')->comment('创建人');
            $table->bigInteger('updated_by')->comment('更新人');
            // 软删除
            $table->softDeletes();

            $table->timestamps();

            $table->index(['shop_id'], 'idx_shop_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('product_spu');
    }
};
