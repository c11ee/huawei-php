<?php

/**
 * 路由同步权限时的固定配置（不从路由解析）
 */
return [
    /*
    |--------------------------------------------------------------------------
    | 归属端定义
    |--------------------------------------------------------------------------
    | key 为归属端标识，与 permissions.guard_name 对应：
    |   system → guard_name=sanctum，管理后台（users 表）
    |   shop   → guard_name=shop，商家后台（shop_admin 表）
    | guard_name 是唯一区分依据，权限归属端不再额外存数字字段。
    */
    'ends' => [
        'system' => [
            'label' => '系统权限',
            'icon' => 'ri:shield-check-line',
            'guard_name' => 'sanctum',
        ],
        'shop' => [
            'label' => '店铺权限',
            'icon' => 'ri:shield-user-line',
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
    | 商家端路由统一以 shop. 开头（如 shop.user.index），与上面两者区分开。
    */
    'route_ends' => [
        'shop.' => 'shop',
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
            'shop_list' => [
                'label' => '店铺列表',
                'icon' => 'ri:store-3-line',
                'sort' => 90,
                // 路由 URI 为 shop，前端页面为 /shop/list/index
                'prefix' => 'shop/list',
                'parent' => 'shop',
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
            'product-audit' => [
                'label' => '审核商品',
                'icon' => 'ri:shield-check-line',
                'sort' => 115,
                // 商品审核路由为 product/audit，对应 product-audit.index
                'prefix' => 'product/audit',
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
            'operation-log' => [
                'label' => '操作日志',
                'module' => 'system',
                'icon' => 'ri:file-list-3-line',
                'sort' => 140,
                'parent' => 'system',
            ],
        ],

        // 商家端菜单
        'shop' => [
            // 店铺管理模块：只放店铺自身相关的账号、角色、日志
            'shop' => [
                'label' => '店铺管理',
                'path' => '/shop',
                'icon' => 'ri:store-2-line',
                'sort' => 10,
                'parent' => null,
            ],
            // 店铺信息（GET /shop/v1，路由名 shop.info.index；编辑店铺信息 PUT /shop/v1，路由名 shop.update）
            'shop.info' => [
                'label' => '店铺信息',
                'icon' => 'ri:store-2-line',
                'sort' => 12,
                // 前端页面：src/views/shop/info/index.vue
                'prefix' => 'shop/info',
                'parent' => 'shop',
            ],
            'shop.user' => [
                'label' => '员工管理',
                'icon' => 'ri:team-line',
                'sort' => 15,
                // 前端页面：src/views/shop/user/index.vue
                'prefix' => 'shop/user',
                'parent' => 'shop',
            ],
            'shop.role' => [
                'label' => '角色管理',
                'icon' => 'ri:admin-fill',
                'sort' => 20,
                // 前端页面：src/views/shop/role/index.vue
                // 权限在角色列表的「权限」抽屉中勾选，不再单独提供权限管理页面
                'prefix' => 'shop/role',
                'parent' => 'shop',
            ],
            // 商家端路由名形如 shop.operation-log.index，资源名为 shop.operation-log
            'shop.operation-log' => [
                'label' => '操作日志',
                'icon' => 'ri:file-list-3-line',
                'sort' => 25,
                // 前端页面：src/views/shop/operation-log/index.vue
                'prefix' => 'shop/operation-log',
                'parent' => 'shop',
            ],

            // 商品管理模块：商品列表、分类、品牌、规格
            'product' => [
                'label' => '商品管理',
                'path' => '/product',
                'icon' => 'ep:goods',
                'sort' => 30,
                'parent' => null,
            ],
            'shop.product' => [
                'label' => '商品列表',
                'icon' => 'ri:shopping-bag-3-line',
                'sort' => 35,
                // 前端页面：src/views/shop/product/index.vue
                'prefix' => 'shop/product',
                'parent' => 'product',
            ],
            'shop.category' => [
                'label' => '分类管理',
                'icon' => 'ri:apps-2-line',
                'sort' => 37,
                // 前端页面：src/views/shop/category/index.vue
                'prefix' => 'shop/category',
                'parent' => 'product',
            ],
            'shop.brand' => [
                'label' => '品牌管理',
                'icon' => 'ant-design:trademark-outlined',
                'sort' => 40,
                // 前端页面：src/views/shop/brand/index.vue
                'prefix' => 'shop/brand',
                'parent' => 'product',
            ],
            'shop.spec-template' => [
                'label' => '商品规格',
                'icon' => 'ri:stack-line',
                'sort' => 45,
                // 前端页面：src/views/shop/spec-template/index.vue
                'prefix' => 'shop/spec-template',
                'parent' => 'product',
            ],

            // 附件管理模块：文件夹与附件（与系统端 attachment 模块一致，直接作为模块）
            'shop.attachment' => [
                'label' => '附件管理',
                'path' => '/attachment',
                'icon' => 'ri:folder-2-line',
                'sort' => 50,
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
        'shop_list.index' => '店铺列表',
        'shop_list.updateStatus' => '修改店铺状态',
        'shop_account.index' => '店铺账号列表',
        'shop_account.store' => '添加店铺账号',
        'shop_account.updateStatus' => '启停店铺账号',
        'folder.tree'   => '文件树',
        'folder.store'  => '文件添加',
        'folder.destroy'  => '文件删除',
        'folder.update'  => '文件更新',
        'attachment.index'  => '文件列表',
        'attachment.destroy'  => '文件删除',
        'attachment.restore'  => '文件还原',
        'attachment.upload'  => '文件上传',
        'user.permissions'  => '用户权限',
        'attachment.updateFolderId'  => '批量修改文件夹绑定',
        // 商家端文件夹与附件权限按钮
        'shop.folder.tree'  => '文件树',
        'shop.folder.store'  => '文件添加',
        'shop.folder.destroy'  => '文件删除',
        'shop.folder.update'  => '文件更新',
        'shop.attachment.index'  => '文件列表',
        'shop.attachment.destroy'  => '文件删除',
        'shop.attachment.restore'  => '文件还原',
        'shop.attachment.upload'  => '文件上传',
        'shop.attachment.updateFolderId'  => '批量修改文件夹绑定',
        'product.index'  => '商品列表',
        'product.updateCategory'  => '批量修改分类',
        'product-audit.audit'  => '商品审核',
        'shop.product.index'  => '商品列表',
        'shop.product.updateCategory'  => '批量修改分类',
        'shop.category.index' => '分类列表',
        'shop.brand.index' => '品牌列表',
        'shop.spec-template.index' => '规格模板列表',
        'shop.role.permissions_index' => '角色权限列表',
        'shop.info.index' => '查看店铺信息',
        'shop.update' => '编辑店铺信息',
        'shop.user.updateProfile' => '修改个人信息',
    ],
];
