<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Spatie\Permission\Guard;

class PermissionRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        // 唯一性按归属端（guard_name）校验，未传时回退到当前登录端
        $guardName = $this->guardName();

        return [
            'key' =>  [
                'required',
                'string',
                'max:255',
                // 校验是否有重复：同一归属端（guard_name）内唯一，两端可使用相同标识
                Rule::unique('permissions', 'name')
                    ->where('guard_name', $guardName)
                    // 校验唯一时, 忽略某一行
                    ->ignore(
                        $this->isMethod('POST') ? null : $this->route('id')
                    ),
            ],
            'name' => 'required|string|max:255',
            'path' => 'nullable|string|max:255',
            'icon' => 'nullable|string|max:255',
            'type' => 'required|integer|in:1,2',
            'sort' => 'required|integer|min:0',
            'remark' => 'nullable|string|max:255',
            'parent_id' => 'nullable|integer|min:0',
            'guard_name' => [
                'nullable',
                'string',
                Rule::in(array_column((array) config('permission_sync.ends', []), 'guard_name')),
            ],
        ];
    }

    /**
     * 归属端 guard_name：表单选择优先，未传时回退到当前登录端
     */
    private function guardName(): string
    {
        if ($this->filled('guard_name')) {
            return (string) $this->input('guard_name');
        }

        $user = $this->user();

        return $user ? Guard::getDefaultName($user) : 'sanctum';
    }

    public function messages(): array
    {
        return [
            'key.required' => '权限标识不能为空',
            'key.string' => '权限标识必须为字符串',
            'key.unique' => '权限标识已存在',
            'name.required' => '权限名称不能为空',
            'path.string' => '权限路径必须为字符串',
            'icon.string' => '权限图标必须为字符串',
            'type.required' => '权限类型不能为空',
            'type.in' => '权限类型必须为1或2',
            'sort.required' => '排序不能为空',
            'sort.integer' => '排序必须为整数',
            'sort.min' => '排序不能小于0',
            'remark.string' => '备注必须为字符串',
            'parent_id.integer' => '父级ID必须为整数',
            'parent_id.min' => '父级ID不能小于0',
            'guard_name.string' => '归属端必须为字符串',
            'guard_name.in' => '归属端不合法',
        ];
    }
}
