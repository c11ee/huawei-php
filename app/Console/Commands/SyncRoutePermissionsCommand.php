<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Routing\Route;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

class SyncRoutePermissionsCommand extends Command
{
    protected $signature = 'permissions:sync-routes
                            {--prefix= : 只同步 URI 以此前缀开头的路由，不传则同步全部后台路由（admin/shop）}
                            {--end= : 只同步指定归属端（system/shop），不传则按路由归属自动判断}
                            {--dry-run : 仅预览，不写入数据库}';

    protected $description = '从路由生成四层权限树：归属端根目录 → 固定模块 → 资源菜单 → 按钮';

    private const ACTION_LABELS = [
        'index'         => '列表',
        'show'          => '详情',
        'store'         => '创建',
        'update'        => '更新',
        'destroy'       => '删除',
        'updateStatus'  => '更新状态',
        'restore'       => '恢复',
        'audit'         => '审核',
    ];

    /**
     * 无需权限点的路由。
     * 这些路由没有 can: 中间件，但同步命令的权限 key 优先取路由 name；
     * 没有 name 时还会退化为按 URI 解析，所以必须显式排除，否则会生成
     * login.post、info.get 之类的无效权限点。
     */
    private const EXCLUDED_URIS = [
        'sanctum/csrf-cookie',
        'admin/v1/login',
        'admin/v1/refresh-token',
        'admin/v1/logout',
        'admin/v1/user/info',
        'admin/v1/user/permissions',
        'shop/v1/login',
        'shop/v1/refresh-token',
        'shop/v1/logout',
        'shop/v1/user/info',
        'shop/v1/user/permissions',
    ];

    /** 归属端配置（来自 config/permission_sync.php 的 ends） */
    private array $ends = [];

    /** 归属端默认标识 */
    private string $defaultEnd = 'system';

    // 入口
    public function handle(): int
    {
        // 参数解析
        $prefix = trim((string) $this->option('prefix'), '/');
        $dryRun = (bool) $this->option('dry-run');
        $end = trim((string) $this->option('end'), '');

        $this->ends = (array) config('permission_sync.ends', []);
        $this->defaultEnd = array_key_first($this->ends) ?: 'system';

        if ($end !== '' && ! isset($this->ends[$end])) {
            $this->error("未知归属端 [{$end}]，可选：" . implode('/', array_keys($this->ends)));

            return self::FAILURE;
        }

        // 获取并过滤路由
        $routes = collect(RouteFacade::getRoutes())
            ->filter(fn(Route $route) => $this->shouldSync($route, $prefix));

        if ($routes->isEmpty()) {
            $this->warn('没有匹配的路由。请检查 --prefix 或路由是否已加载。');

            return self::SUCCESS;
        }

        // 按归属端分组：同一份路由树可能同时包含系统端与店铺端权限
        $grouped = $routes->groupBy(fn(Route $route) => $this->resolveEnd($route, $end));

        $total = 0;
        foreach ($grouped as $endKey => $endRoutes) {
            $endConfig = $this->ends[$endKey] ?? $this->ends[$this->defaultEnd];
            // 归属端只由 guard_name 区分
            $endGuard = (string) $endConfig['guard_name'];

            $this->info(sprintf(
                '同步归属端 [%s]（guard_name=%s），路由 %d 条。',
                $endKey,
                $endGuard,
                $endRoutes->count()
            ));

            $root = $this->rootRow($endKey, $endConfig, $endGuard);
            $modules = $this->moduleRows($endGuard, $endKey);
            $groups = $this->buildResourceGroups($endRoutes, $endGuard, $endKey);

            $this->printPreview($root, $modules, $groups);

            if ($dryRun) {
                continue;
            }

            // 先落归属端根目录，模块统一挂到根下，权限树天然分成「系统权限 / 店铺权限」两个根
            $rootId = Permission::query()->updateOrCreate(
                ['name' => $root['name'], 'guard_name' => $endGuard],
                $root
            )->id;
            $total++;

            $moduleIds = [];
            foreach ($modules as $row) {
                $moduleIds[$row['_slug']] = Permission::query()->updateOrCreate(
                    ['name' => $row['name'], 'guard_name' => $endGuard],
                    array_merge(collect($row)->except('_slug')->all(), ['parent_id' => $rootId])
                )->id;
            }

            $total += count($modules);

            foreach ($groups as $group) {
                $moduleId = $moduleIds[$group['module_slug']] ?? null;
                if (! $moduleId) {
                    continue;
                }

                // 扁平化：资源名与模块 slug 相同时，跳过中间资源菜单，按钮直接挂在模块下
                $isFlat = ($group['resource']['name'] === $group['module_slug']);

                if ($isFlat) {
                    $parentId = $moduleId;
                } else {
                    $resourceModel = Permission::query()->updateOrCreate(
                        ['name' => $group['resource']['name'], 'guard_name' => $endGuard],
                        array_merge($group['resource'], ['parent_id' => $moduleId])
                    );
                    $parentId = $resourceModel->id;
                    $total++;
                }

                foreach ($group['children'] as $child) {
                    Permission::query()->updateOrCreate(
                        ['name' => $child['name'], 'guard_name' => $endGuard],
                        array_merge($child, ['parent_id' => $parentId])
                    );
                    $total++;
                }
            }
        }

        if ($dryRun) {
            $this->info('dry-run 模式，未写入数据库。去掉 --dry-run 后执行写入。');

            return self::SUCCESS;
        }

        $this->info(sprintf('已同步 %d 条权限（模块 + 资源菜单 + 按钮）。', $total));

        return self::SUCCESS;
    }

    /**
     * 解析路由归属端
     *
     * @param  string  $forced  命令行 --end 指定的归属端，非空时优先
     */
    private function resolveEnd(Route $route, string $forced): string
    {
        if ($forced !== '') {
            return $forced;
        }

        $routeEnds = (array) config('permission_sync.route_ends', []);
        $name = $route->getName() ?? '';

        // 按路由 name 前缀匹配，取最长的一条，避免前缀互相覆盖
        $matched = null;
        $matchedLength = 0;
        foreach ($routeEnds as $namePrefix => $endKey) {
            if (Str::startsWith($name, $namePrefix) && strlen($namePrefix) > $matchedLength) {
                $matched = $endKey;
                $matchedLength = strlen($namePrefix);
            }
        }

        return $matched ?: $this->defaultEnd;
    }

    /**
     * 归属端根目录（每个归属端一个根：系统权限 / 店铺权限）
     *
     * @param  array<string, mixed>  $endConfig
     * @return array<string, mixed>
     */
    private function rootRow(string $end, array $endConfig, string $guard): array
    {
        return [
            'name' => 'root.' . $end,
            'guard_name' => $guard,
            'label' => $endConfig['label'] ?? $end,
            'path' => '/root/' . $end,
            'icon' => $endConfig['icon'] ?? '',
            'type' => 1,
            'sort' => 0,
            'remark' => '归属端根目录',
            'parent_id' => 0,
        ];
    }

    /**
     * 模块行数据
     * @return array<int, array<string, mixed>>
     */
    private function moduleRows(string $guard, string $end): array
    {
        $rows = [];

        foreach ($this->menusOf($end) as $slug => $menu) {
            // 只取顶级菜单作为模块（parent 为 null）
            if (array_key_exists('parent', $menu) && $menu['parent'] !== null) {
                continue;
            }

            $rows[] = [
                '_slug' => $slug,
                'name' => 'module.' . $slug,
                'guard_name' => $guard,
                'label' => $menu['label'],
                'path' => $menu['path'] ?? '',
                'icon' => $menu['icon'] ?? '',
                'type' => 1,
                'sort' => min((int) ($menu['sort'] ?? 0), 9999),
                'remark' => '模块',
                'parent_id' => 0,
            ];
        }

        return $rows;
    }

    /**
     * 取指定归属端的菜单配置
     */
    private function menusOf(string $end): array
    {
        $menus = (array) config('permission_sync.menus', []);

        return (array) ($menus[$end] ?? []);
    }

    /**
     * 构建资源组
     * @return array<int, array{module_slug: string, resource: array<string, mixed>, children: array<int, array<string, mixed>>}>
     */
    private function buildResourceGroups(Collection $routes, string $guard, string $end): array
    {
        $menusConfig = $this->menusOf($end);
        $grouped = $routes->groupBy(fn(Route $route) => $this->parseRoute($route)['resource']);
        $groups = [];
        // 每个模块下的排序游标：同级依次 +5，且不超过 9999
        $cursors = [];

        foreach ($grouped as $resource => $resourceRoutes) {
            // 配置了 prefix 的菜单优先按 prefix 匹配路由资源，否则用菜单 key 匹配
            $menuKey = $this->resolveMenuKey($menusConfig, $resource);

            if ($menuKey === null) {
                $this->warn("资源 [{$resource}] 未在 config/permission_sync.php 的 menus 中配置，已跳过。");

                continue;
            }

            $cfg = $menusConfig[$menuKey];

            // 确定模块 slug：如果资源有 parent，则归到 parent 模块；否则自身就是模块
            $moduleSlug = null;
            if (isset($cfg['parent']) && $cfg['parent'] !== null) {
                $moduleSlug = $cfg['parent'];
            } else {
                $moduleSlug = $menuKey;
            }

            if (! isset($menusConfig[$moduleSlug])) {
                $this->warn("资源 [{$resource}] 的 module [{$moduleSlug}] 在 menus 中未找到，已跳过。");

                continue;
            }

            $moduleSort = (int) ($menusConfig[$moduleSlug]['sort'] ?? 0);
            $indexRoute = $resourceRoutes->first(
                fn(Route $route) => ($this->parseRoute($route)['action'] ?? '') === 'index'
            );

            $modulePath = trim((string) ($menusConfig[$moduleSlug]['path'] ?? ''), '/');

            // 资源菜单与模块同名时，跳过中间层，按钮直接挂在模块下
            $isFlat = ($menuKey === $moduleSlug);
            $cursors[$moduleSlug] = min($cursors[$moduleSlug] ?? $moduleSort, 9999);

            // 资源菜单排序优先取配置的 sort，未配置时按模块排序游标依次 +5
            if (isset($cfg['sort'])) {
                $resourceSort = (int) $cfg['sort'];
            } else {
                if (! $isFlat) {
                    $cursors[$moduleSlug] = min($cursors[$moduleSlug] + 5, 9999);
                }
                $resourceSort = $cursors[$moduleSlug];
            }

            // 按钮排序以当前资源菜单的排序为基准继续递增
            $cursors[$moduleSlug] = min($resourceSort, 9999);

            // 配置了 prefix 时以前缀作为前端路径，不再从路由推导
            $prefix = trim((string) ($cfg['prefix'] ?? ''), '/');
            $resourcePath = $prefix !== ''
                ? '/' . $prefix
                : ($modulePath ? '/' . $modulePath : '') . $this->frontendPath($indexRoute, $resource);

            $resourceRow = [
                'name' => $menuKey,
                'guard_name' => $guard,
                'label' => $cfg['label'] ?? Str::headline($menuKey),
                'path' => $resourcePath . '/index',
                'icon' => $cfg['icon'] ?? '',
                'type' => 1,
                'sort' => $resourceSort,
                'remark' => '资源菜单',
                'parent_id' => 0,
            ];

            $children = [];
            $customLabels = (array) config('permission_sync.labels', []);

            foreach ($resourceRoutes as $route) {
                $parsed = $this->parseRoute($route);
                $permissionKey = $this->permissionKey($route);
                $cursors[$moduleSlug] = min($cursors[$moduleSlug] + 5, 9999);

                $children[] = [
                    'name' => $permissionKey,
                    'guard_name' => $guard,
                    'label' => $customLabels[$permissionKey] ?? $this->permissionLabel($parsed, $cfg['label'] ?? $resource),
                    'path' => '',
                    'icon' => '',
                    'type' => 2,
                    'sort' => $cursors[$moduleSlug],
                    'remark' => implode('|', $route->methods()),
                    'parent_id' => 0,
                ];
            }

            $groups[] = [
                'module_slug' => $moduleSlug,
                'resource' => $resourceRow,
                'children' => $children,
            ];
        }

        return $groups;
    }

    /**
     * 匹配路由资源对应的菜单 key
     * 指定了 prefix 的菜单按 prefix 匹配，其余按资源名匹配
     *
     * @param  array<string, mixed>  $menusConfig
     */
    private function resolveMenuKey(array $menusConfig, string $resource): ?string
    {
        foreach ($menusConfig as $key => $menu) {
            $prefix = trim((string) ($menu['prefix'] ?? ''), '/');

            if ($prefix !== '' && $prefix === $resource) {
                return $key;
            }
        }

        return isset($menusConfig[$resource]) ? $resource : null;
    }

    /**
     * 打印预览
     *
     * @param  array<string, mixed>  $root
     * @param  array<int, array<string, mixed>>  $modules
     * @param  array<int, array{module_slug: string, resource: array<string, mixed>, children: array<int, array<string, mixed>>}>  $groups
     */
    private function printPreview(array $root, array $modules, array $groups): void
    {
        $rows = [];

        $rows[] = [
            $root['name'],
            $root['label'],
            '根',
            '—',
            $root['path'],
        ];

        foreach ($modules as $module) {
            $rows[] = [
                $module['name'],
                $module['label'],
                '模块',
                $root['name'],
                $module['path'],
            ];
        }

        foreach ($groups as $group) {
            $moduleName = 'module.' . $group['module_slug'];
            $resource = $group['resource'];
            $isFlat = ($resource['name'] === $group['module_slug']);

            if (! $isFlat) {
                $rows[] = [
                    $resource['name'],
                    $resource['label'],
                    '菜单',
                    $moduleName,
                    $resource['path'],
                ];
            }

            foreach ($group['children'] as $child) {
                $rows[] = [
                    $child['name'],
                    $child['label'],
                    '按钮',
                    $isFlat ? $moduleName : $resource['name'],
                    $child['path'] ?: '—',
                ];
            }
        }

        $this->table(['key (name)', 'label', 'type', 'parent', 'path'], $rows);
    }

    /** 前端路由 path：去 api 前缀、去 v1/v2 等版本段、去 admin 前缀 */
    private function frontendPath(?Route $indexRoute, string $resource): string
    {
        if (! $indexRoute) {
            return '/' . $resource;
        }

        $segments = collect(explode('/', $indexRoute->uri()))
            ->reject(fn(string $segment) => $segment === '' || $segment === 'api' || $segment === 'admin')
            ->reject(fn(string $segment) => $this->isApiVersionSegment($segment))
            ->reject(fn(string $segment) => str_starts_with($segment, '{'))
            ->values();

        return '/' . $segments->implode('/');
    }

    /**
     * 是否是 API 版本段
     */
    private function isApiVersionSegment(string $segment): bool
    {
        return (bool) preg_match('/^v\d+$/i', $segment);
    }

    /**
     * 解析路由
     * @return array{resource: string, action: string}
     */
    private function parseRoute(Route $route): array
    {
        $name = $route->getName();

        if ($name && str_contains($name, '.')) {
            // 路由名可能带归属端前缀（如 shop.user.index），按最后一个点切分，
            // 前面的整体作为资源名（shop.user），避免资源被误判为 shop
            $position = strrpos($name, '.');
            $resource = substr($name, 0, $position);
            $action = substr($name, $position + 1);

            // 将文件夹路由映射到附件管理（含商家端 shop.folder）
            if ($resource === 'folder' || $resource === 'shop.folder') {
                $resource = $resource === 'shop.folder' ? 'shop.attachment' : 'attachment';
            }

            return ['resource' => $resource, 'action' => $action];
        }

        $segments = collect(explode('/', $route->uri()))
            ->reject(fn(string $segment) => $segment === '' || $segment === 'api')
            ->reject(fn(string $segment) => $this->isApiVersionSegment($segment))
            ->reject(fn(string $segment) => str_starts_with($segment, '{'))
            ->values();

        $resource = $segments->last() ?? 'unknown';
        if ($resource === 'folder') {
            $resource = 'attachment';
        }

        return [
            'resource' => $resource,
            'action' => strtolower($route->methods()[0] ?? 'get'),
        ];
    }

    /**
     * 是否同步路由
     */
    private function shouldSync(Route $route, string $prefix): bool
    {
        if ($route->getActionName() === 'Closure') {
            return false;
        }

        $uri = $route->uri();

        if ($prefix !== '' && ! Str::startsWith($uri, $prefix)) {
            return false;
        }

        if (in_array($uri, ['up', 'storage/{path}'], true)) {
            return false;
        }

        // 用户端（api 前缀）路由不属于后台权限体系
        if (Str::startsWith($uri, 'api/')) {
            return false;
        }

        // 排除 common 前缀下的公共路由（如上传、用户偏好等）
        if (Str::contains($uri, '/common/') || Str::startsWith($uri, 'common/')) {
            return false;
        }

        // 排除登录/登出/刷新 token/个人信息等认证路由，不需要权限点
        if (in_array($uri, self::EXCLUDED_URIS, true)) {
            return false;
        }

        return true;
    }

    /**
     * 权限key
     */
    private function permissionKey(Route $route): string
    {
        if ($name = $route->getName()) {
            return $name;
        }

        $parsed = $this->parseRoute($route);

        return $parsed['resource'] . '.' . $parsed['action'];
    }

    /**
     * @param  array{resource: string, action: string}  $parsed
     */
    private function permissionLabel(array $parsed, string $resourceLabel): string
    {
        $actionLabel = self::ACTION_LABELS[$parsed['action']] ?? $parsed['action'];

        return $resourceLabel . $actionLabel;
    }
}