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
        Schema::table('roles', function (Blueprint $table) {
            // 状态字段
            $table->integer('status')->after('name')->default(0);
            // 角色描述
            $table->string('description')->after('status')->default('');
            // 店铺ID：NULL 表示系统角色，有值表示店铺角色（roles 为 MyISAM 不支持外键，关联由代码维护）
            $table->unsignedBigInteger('shop_id')->nullable()->after('description')->comment('店铺ID NULL:系统角色 有值:店铺角色');

            // 改为店铺内唯一索引
            $table->unique(['shop_id', 'name', 'guard_name'], 'uk_roles_shop_name_guard');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            // 删除店铺内唯一索引
            $table->dropUnique('uk_roles_shop_name_guard');
            // 删除状态字段
            $table->dropColumn('status');
            // 删除角色描述
            $table->dropColumn('description');
            // 删除店铺ID
            $table->dropColumn('shop_id');
        });
    }
};
