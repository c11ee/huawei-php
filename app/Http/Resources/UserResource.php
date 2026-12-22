<?php

namespace App\Http\Resources;

use App\Models\System\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    /**
     * 关联用户为空时返回 null, 否则包装为资源
     */
    public static function nullable(?User $user): ?self
    {
        return $user ? new self($user) : null;
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'username' => $this->username,
            'nickname' => $this->name,
            'phone' => $this->phone,
            'avatar' => $this->avatar,
            'status' => $this->status,
            // 角色 ID 从 spatie 关联读取，旧 role_ids 字段不再维护
            'role_ids' => $this->roles->pluck('id')->implode(','),
            'role_names' => $this->roles->pluck('name')->implode(','),
            'created_at' => $this->created_at->format('Y-m-d H:i:s'),
            'updated_at' => $this->updated_at->format('Y-m-d H:i:s'),
            'created_at_ts' => $this->created_at?->timestamp ?? 0,
            'updated_at_ts' => $this->updated_at?->timestamp ?? 0,
        ];
    }
}
