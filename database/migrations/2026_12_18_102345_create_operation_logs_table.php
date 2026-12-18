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
        Schema::create('operation_logs', function (Blueprint $table) {
            $table->comment('操作日志表');

            $table->id();

            /** 
             * 操作人信息
             */
            $table->unsignedBigInteger('operator_id')->nullable()->comment('操作人ID');
            $table->string('operator_type', 20)->default('system')
                ->comment('操作人类型 system: 管理端 shop: 商家 app: 消费者 task: 任务');
            $table->string('operator_name', 64)->default('')->comment('操作人名称快照');

            /** 
             * 店铺信息
             * 平台操作时 shop_id 为 NULL
             */
            $table->unsignedBigInteger('shop_id')->nullable()->comment("店铺ID NULL: 平台操作");

            /** 操作模块和动作 */
            $table->string('module', 32)->comment('操作模块 如 product/shop/order/user');
            $table->string('action', 32)->comment('操作动作 如 store/update/destroy/audit');

            /** 被操作对象 */
            $table->string('target_type', 50)->nullable()->comment('对象类型别名 如 product_spu/order/shop');
            $table->unsignedBigInteger('target_id')->nullable()->comment('对象ID');
            $table->string('target_name', 255)->nullable()->comment("对象名称快照");

            /** 操作描述 */
            $table->string('description', 255)->nullable()->comment("操作描述");

            /** 数据变更快照 */
            $table->json('old_values')->nullable()->comment("变更前数据");
            $table->json('new_values')->nullable()->comment("变更后数据");

            /** 请求信息 */
            $table->string('ip', 45)->nullable()->comment("请求IP");
            $table->string('user_agent', 500)->nullable()->comment('浏览器UA');
            $table->string('request_method', 10)->nullable()->comment('请求方法');
            $table->string('request_url', 500)->nullable()->comment('请求地址 含查询参数(已脱敏)');
            // 请求参数快照，写入前必须剔除密码、令牌、身份证号等敏感字段
            $table->json('request_params')->nullable()->comment('请求参数快照(已脱敏)');
            $table->string('trace_id', 64)->nullable()->comment('链路ID');

            /** 执行结果 */
            $table->unsignedTinyInteger('status')->default(1)->comment('执行结果 0: 失败 1: 成功');
            $table->string('error_msg', 255)->default('')->comment('失败原因');
            $table->unsignedInteger('duration_ms')->default(0)->comment('执行耗时 毫秒');

            /*
             * 操作时间
             * 日志只增不改，只保留 created_at 作为操作时间，不设 updated_at
             * 对应模型需关闭自动时间戳（public $timestamps = false）
             */
            $table->dateTime('created_at')
                ->useCurrent()
                ->comment('操作时间');

            /*
             * 索引
             */

            // 店铺日志列表、店铺时间范围查询
            $table->index(
                ['shop_id', 'created_at', 'id'],
                'idx_log_shop_created'
            );

            // 店铺按模块筛选
            $table->index(
                ['shop_id', 'module', 'created_at', 'id'],
                'idx_log_shop_module_created'
            );

            // 按操作人查询
            // operator_id 在 system/shop/app 三套主体表中各自独立编号，必须带 operator_type 一起查询
            $table->index(
                ['operator_type', 'operator_id', 'created_at', 'id'],
                'idx_log_operator_created'
            );

            // 失败日志巡检（status = 0 占比极低，配合时间范围选择性高）
            $table->index(
                ['status', 'created_at', 'id'],
                'idx_log_status_created'
            );

            // 按业务对象查询历史操作
            $table->index(
                ['target_type', 'target_id', 'created_at', 'id'],
                'idx_log_target'
            );

            // 通过链路ID关联应用日志
            $table->index('trace_id', 'idx_log_trace');

            // 平台日志、全局时间范围查询
            $table->index(
                ['created_at', 'id'],
                'idx_log_created'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('operation_logs');
    }
};
