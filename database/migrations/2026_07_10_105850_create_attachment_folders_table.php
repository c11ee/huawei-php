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
        Schema::create('attachment_folders', function (Blueprint $table) {
            $table->comment('附件文件夹表');

            $table->id();
            $table->foreignId('shop_id')->constrained('shop')->nullable()->comment('店铺ID');
            $table->unsignedBigInteger('user_id');
            $table->string('name');
            $table->unsignedBigInteger('parent_id')->default(0); // 0代表根目录
            $table->unsignedBigInteger('sort')->default(0);
            $table->timestamps();

            $table->index('parent_id');
            $table->index('shop_id', 'idx_shop_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('attachment_folders');
    }
};
