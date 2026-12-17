<?php

namespace App\Traits;

use App\Http\Resources\PermissionResource;
use App\Models\Shop\ShopAdmin;
use App\Models\System\User;
use App\Traits\TreeTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Guard;

trait PermissionPayloadTrait
{
    use TreeTrait;

    protected array $superRoles = ['超级管理员'];

    protected function permissionPayload(Model $user): array
    {
        $separated = $this->separatePermissions(
            PermissionResource::collection($this->resolvePermissions($user))->resolve()
        );

        return [
            'menu_permissions'   => $separated['menu_permissions'],
            'button_permissions' => array_map(function ($item) {
                return $item['key'];
            }, $separated['button_permissions']),
        ];
    }

    protected function resolvePermissions(ShopAdmin|User $user): Collection
    {
        if (! method_exists($user, 'hasAnyRole') || ! method_exists($user, 'getAllPermissions')) {
            return collect();
        }

        // 店铺主账号（已开通店铺且无上级账号）直接返回店铺端全部权限
        if ($user instanceof ShopAdmin && $user->apply_id && $user->parent_id === null) {
            return Permission::query()
                ->where('guard_name', 'shop')
                ->get();
        }

        if ($user->hasAnyRole($this->superRoles)) {
            return Permission::query()
                ->where('guard_name', Guard::getDefaultName($user))
                ->get();
        }

        return $user->getAllPermissions();
    }

    protected function separatePermissions(array $permissions): array
    {
        $menuPermissions = [];
        $buttonPermissions = [];

        foreach ($permissions as $permission) {
            if ($permission['type'] === 1) {
                $menuPermissions[] = $permission;
            } else {
                $buttonPermissions[] = $permission;
            }
        }

        return [
            'menu_permissions'   => $this->stripRootMenus($this->buildTree($menuPermissions)),
            'button_permissions' => $buttonPermissions,
        ];
    }

    /**
     * 去掉归属端根目录（root.system / root.shop）这一层，
     * 根目录只用于权限树分组，前端菜单直接从模块开始
     */
    protected function stripRootMenus(array $menus): array
    {
        $result = [];

        foreach ($menus as $menu) {
            if (str_starts_with((string) ($menu['key'] ?? ''), 'root.')) {
                foreach ($menu['children'] ?? [] as $child) {
                    $result[] = $child;
                }

                continue;
            }

            $result[] = $menu;
        }

        return $result;
    }
}
