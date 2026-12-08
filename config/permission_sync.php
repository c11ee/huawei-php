<?php

/**
 * 路由同步权限时的固定配置（不从路由解析）
 */
return [
    /*
    |--------------------------------------------------------------------------
    | 归属端定义
    |--------------------------------------------------------------------------
    | key 为归属端标识，与 permissions.permission_type 对应：
    |   system → permission_type=0，guard_name=sanctum，管理后台（users 表）
    |   shop   → permission_type=1，guard_name=shop，商家后台（shop_admin 表）
    | permission_type 与 guard_name 必须成对使用，否则 can: 中间件无法区分两端，
    | 管理员与商家会互相看到对方的权限。
    */
    'ends' => [
        'system' => [
            'label' => '系统权限',
            'permission_type' => 0,
            'guard_name' => 'sanctum',
        ],
        'shop' => [
            'label' => '店铺权限',
            'permission_type'  => 1,
            'guard_name' => 'shop',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | 路由归属端
    |--------------------------------------------------------------------------
    | key 为路由 name 前缀，值为归属端标识（对应上面的 ends）。
    | 未在此列出的路由默认归属 system。
    | 注意：管理后台的「店铺申请审核」路由名以 shop_apply 开头，属于 system；
    | 管理后台的「店铺账号」路由名以 shop_account 开头，同样属于 system；
    | 商家端路由统一以 shop_admin 开头，避免与它们混淆。
    */
    'route_ends' => [
        'shop_admin' => 'shop',
    ],

    /*
    |--------------------------------------------------------------------------
    | 各归属端的菜单配置
    |--------------------------------------------------------------------------
    | key 为归属端标识，值为该端的「模块 → 资源菜单」配置。
    | 顶层菜单（parent 为 null）作为模块，模块下的作为资源菜单。
    */
    'menus' => [
        'system' => [
            'shop' => [
                'label' => '店铺管理',
                'path' => '/shop',
                'icon' => 'ri:store-2-line',
                'sort' => 85,
                'parent' => null,
            ],
            'shop_apply' => [
                'label' => '店铺申请',
                'path' => '/shop/apply',
                'icon' => 'ri:file-list-3-line',
                'sort' => 95,
                // 前端路径，避免与模块 path 重复拼接
                'prefix' => 'shop/apply',
                'parent' => 'shop',
            ],
            'shop_account' => [
                'label' => '店铺账号',
                'icon' => 'ri:user-shared-line',
                'sort' => 100,
                // 路由 URI 为 shop/admin，前端页面为 /shop/admin/index
                'prefix' => 'shop/admin',
                'parent' => 'shop',
            ],

            'product' => [
                'label' => '商品管理',
                'path' => '/product',
                'icon' => 'ep:goods',
                'sort' => 90,
                'parent' => null,
            ],
            'brand' => [
                'label' => '品牌管理',
                'icon' => 'ant-design:trademark-outlined',
                'sort' => 95,
                'parent' => 'product',
            ],
            'category' => [
                'label' => '分类管理',
                'icon' => 'ri:apps-2-line',
                'sort' => 100,
                'parent' => 'product',
            ],
            'spec-template' => [
                'label' => '商品规格',
                'icon' => 'ri:stack-line',
                'sort' => 105,
                'parent' => 'product',
            ],
            'product-list' => [
                'label' => '商品列表',
                'icon' => 'ri:shopping-bag-3-line',
                'sort' => 110,
                // 商品列表路由前缀为 product，匹配 product.index 权限
                'prefix' => 'product',
                'parent' => 'product',
            ],

            'attachment' => [
                'label' => '附件管理',
                'path' => '/attachment',
                'icon' => 'ri:folder-2-line',
                'sort' => 95,
                'parent' => null,
            ],

            'system' => [
                'label' => '系统配置',
                'path' => '/system',
                'icon' => 'ri:settings-3-line',
                'sort' => 100,
                'parent' => null,
            ],
            'permissions' => [
                'label' => '权限管理',
                'icon' => 'ep:menu',
                'sort' => 110,
                'parent' => 'system',
            ],
            'role' => [
                'label' => '角色管理',
                'module' => 'system',
                'icon' => 'ri:admin-fill',
                'sort' => 120,
                'parent' => 'system',
            ],
            'user' => [
                'label' => '用户管理',
                'module' => 'system',
                'icon' => 'ri:admin-line',
                'sort' => 130,
                'parent' => 'system',
            ],
        ],

        // 商家端菜单
        'shop' => [
            'shop_admin' => [
                'label' => '店铺管理',
                'path' => '/shop',
                'icon' => 'ri:store-2-line',
                'sort' => 10,
                'parent' => null,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | 自定义权限按钮标签
    |--------------------------------------------------------------------------
    | key 为路由 name（权限 key），value 为显示标签。
    | 未配置的按钮会自动根据「资源 label + 动作」生成。
    */
    'labels' => [
        'shop_apply.audit'  => '店铺审核',
        'shop_account.index' => '店铺账号列表',
        'shop_account.store' => '添加店铺账号',
        'shop_account.updateStatus' => '启停店铺账号',
        'folder.tree'   => '文件树',
        'folder.store'  => '文件添加',
        'folder.destroy'  => '文件删除',
        'attachment.restore'  => '文件还原',
        'user.permissions'  => '用户权限',
        'attachment.updateFolderId'  => '批量修改文件夹绑定',
        'product.index'  => '商品列表',
        'product.updateCategory'  => '批量修改分类',
    ],
];
