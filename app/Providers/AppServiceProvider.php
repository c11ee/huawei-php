<?php

namespace App\Providers;

use App\Models\Shop\ShopAdmin;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Schema::defaultStringLength(125);

        // 超管角色跳过所有权限检查
        Gate::before(function ($user) {
            if ($user->hasRole('超级管理员')) {
                return true;
            }

            // 店铺主账号（已开通店铺且无上级账号）默认拥有店铺端全部接口权限
            if ($user instanceof ShopAdmin && $user->apply_id && $user->parent_id === null) {
                return true;
            }

            return null;
        });
    }
}
