<?php

namespace App\Http\Requests;

use App\Models\Shop\ShopAdmin;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RoleRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * 从当前登录账号解析归属店铺 ID：系统端返回 null，商家端返回所属店铺 ID
     * 不信任前端传入的 shop_id，避免越权操作其他店铺的角色
     */
    public function resolveShopId(): ?int
    {
        $user = $this->user();

        return $user instanceof ShopAdmin ? $user->resolveShopId() : null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        // 归属端：sanctum=系统角色，shop=店铺角色
        $guardName = $this->input('guard_name');
        // 系统角色 shop_id 为 NULL，店铺角色取当前登录账号所属店铺 ID
        $shopId = $this->resolveShopId();

        return [
            'name' => [
                'required',
                'string',
                'max:255',
                // 保留名称，不允许用户创建该名称的角色
                'not_in:超级管理员',
                // 同名判定按「归属端 + 店铺」隔离：系统角色比系统角色，店铺角色只比本店铺
                Rule::unique('roles', 'name')
                    // 先按归属端隔离：sanctum 与 shop 两边互不干扰
                    ->where('guard_name', $guardName)
                    // 再按店铺隔离：
                    // shop_id 为 NULL → 系统角色，只和 shop_id IS NULL 的系统角色判重
                    // shop_id 有值 → 店铺角色，只和同一店铺（shop_id 相同）的角色判重，不同店铺可同名
                    ->where(fn($query) => $shopId === null
                        ? $query->whereNull('shop_id')
                        : $query->where('shop_id', $shopId))
                    // 编辑时排除当前角色自身，否则会把「自己」当成重名：
                    // - PUT /role/{id} 时 $this->route('id') 取到路由参数 id，相当于 AND id <> 当前id
                    // - POST /role 新建时取不到 id 为 null，相当于不做排除、全量判重
                    ->ignore($this->route('id')),
            ],
            // 状态：0=禁用，1=启用
            'status' => 'required|integer|in:0,1',
            // 角色描述，可为空，最多 255 字符
            'description' => 'nullable|string|max:255',
            // 分配的权限ID数组，可为空数组；每项必须是已存在的权限ID
            'permission_ids' => 'array',
            'permission_ids.*' => 'integer|exists:permissions,id',
            // 归属端必填，只能是系统端 sanctum 或店铺端 shop
            'guard_name' => 'required|in:sanctum,shop',
        ];
    }

    /**
     * 自定义中文校验提示
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => '角色名称不能为空',
            'name.string' => '角色名称必须为字符串',
            'name.max' => '角色名称不能超过255个字符',
            'name.not_in' => '角色名称不能为「超级管理员」',
            'name.unique' => '角色名称已存在',
            'status.required' => '状态不能为空',
            'status.integer' => '状态必须为整数',
            'status.in' => '状态只能为0或1',
            'description.max' => '角色描述不能超过255个字符',
            'description.string' => '角色描述必须为字符串',
            'permission_ids.array' => '权限ID必须为数组',
            'permission_ids.*.integer' => '权限ID必须为整数',
            'permission_ids.*.exists' => '权限ID不存在',
            'guard_name.required' => 'guard名称不能为空',
            'guard_name.in' => 'guard名称只能为sanctum或shop',
        ];
    }
}
