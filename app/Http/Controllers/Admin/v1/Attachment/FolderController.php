<?php

namespace App\Http\Controllers\Admin\v1\Attachment;

use App\Http\Controllers\Controller;
use App\Traits\RecordsOperationLog;
use App\Traits\RecycleFolderTrait;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Models\Attachment\Folder;

class FolderController extends Controller
{
    use RecycleFolderTrait, RecordsOperationLog;

    /**
     * 获取文件夹树
     */
    public function tree(Request $request)
    {
        $shopId = $this->resolveShopId($request);
        // 平台端默认仅看平台文件夹(shop_id is null)，传 all_shops=1 查看所有店铺文件夹；商家端始终只看本店铺
        $allShops = $shopId === null && $request->boolean('all_shops');
        $tree = Folder::query()
            ->when(!$allShops, fn($query) => $query->where('shop_id', $shopId))
            ->where('parent_id', 0)
            ->where('recycle', 0)
            ->with('children')
            ->orderBy('sort')
            ->get();
        return ApiResponse::success($tree);
    }

    /** 
     * 创建文件夹
     */
    public function store(Request $request)
    {
        $shopId = $this->resolveShopId($request);
        $request->validate([
            // 名称唯一性限定在同一店铺范围内（平台端 shop_id 为 null）
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('attachment_folders', 'name')
                    ->where(fn($query) => $shopId === null ? $query->whereNull('shop_id') : $query->where('shop_id', $shopId)),
            ],
            'parent_id' => 'nullable|integer',
            'sort' => 'nullable|integer',
        ], [
            'name.required' => '文件夹名称不能为空',
            'name.unique' => '文件夹名称已存在',
            'parent_id.exists' => '父文件夹不存在',
            'sort.between' => '排序值必须在0到255之间',
        ]);

        $user = $request->user();
        $data = [
            'user_id'   => $user->id,
            'name'      => $request->name,
            'parent_id' => $request->parent_id ?? 0,
            'sort'      => $request->sort ?? 0,
            'shop_id'   => $shopId,
        ];
        $folder = null;

        $this->transactionWithLog([
            'module'      => 'folder',
            'action'      => 'create',
            'target_type' => 'folder',
            'target_name' => $data['name'],
            'description' => '新建文件夹',
        ], function () use ($data, &$folder) {
            $folder = Folder::create($data);

            return [[
                'target_id'  => $folder->id,
                'new_values' => $this->folderLogSnapshot($folder),
            ]];
        });

        return ApiResponse::success($folder, '新建成功');
    }

    /** 更新文件夹 */
    public function update(Request $request, string $id)
    {
        $shopId = $this->resolveShopId($request);
        $request->validate([
            // 名称唯一性限定在同一店铺范围内（平台端 shop_id 为 null）
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('attachment_folders', 'name')
                    ->ignore($id)
                    ->where(fn($query) => $shopId === null ? $query->whereNull('shop_id') : $query->where('shop_id', $shopId)),
            ],
            'parent_id' => 'nullable|integer',
            'sort' => 'nullable|integer',
        ], [
            'name.required' => '文件夹名称不能为空',
            'name.unique' => '文件夹名称已存在',
            'parent_id.exists' => '父文件夹不存在',
            'sort.between' => '排序值必须在0到255之间',
        ]);

        // 只能更新当前店铺范围内的文件夹（平台端为 shop_id is null）
        $folder = Folder::where('shop_id', $shopId)->where('id', $id)->first();
        if (!$folder) {
            return ApiResponse::error('文件夹不存在');
        }

        // 父文件夹也必须在当前店铺范围内，且不能指向自身
        $parentId = (int) ($request->parent_id ?? 0);
        if ($parentId !== 0) {
            if ($parentId === (int) $folder->id) {
                return ApiResponse::error('父文件夹不能是自身');
            }
            if (!Folder::where('shop_id', $shopId)->where('id', $parentId)->exists()) {
                return ApiResponse::error('父文件夹不存在');
            }
        }

        $user = $request->user();
        // 仅更新可编辑字段，shop_id 保持不变
        $data = [
            'user_id'   => $user->id,
            'name'      => $request->name,
            'parent_id' => $parentId,
            'sort'      => $request->sort ?? 0,
        ];

        $this->transactionWithLog([
            'module'      => 'folder',
            'action'      => 'update',
            'target_type' => 'folder',
            'target_name' => $data['name'],
            'description' => '更新文件夹',
        ], function () use ($folder, $data) {
            $folder->update($data);

            return [[
                'target_id'   => $folder->id,
                'target_name' => $folder->name ?? '',
                'new_values'  => $this->folderLogSnapshot($folder),
            ]];
        });

        return ApiResponse::success($folder, '更新成功');
    }

    /**
     * 删除文件夹
     * @description
     * 接收文件夹id(支持逗号分隔批量删除)
     * 使用 recycle 字段判断是否删除还是移到回收站
     */
    public function destroy(Request $request)
    {
        $shopId = $this->resolveShopId($request);
        $validated = $request->validate([
            'ids' => ['required', 'string'],
        ]);

        $ids = $this->parseIds($validated['ids']);
        if ($ids === []) {
            return ApiResponse::error('参数错误');
        }

        // recycle = 1 移到回收站, recycle = 0 永久删除
        $isRecycle = (bool) $request->input('recycle', 1);

        $this->transactionWithLog([
            'module'      => 'folder',
            'action'      => $isRecycle ? 'update' : 'destroy',
            'target_type' => 'folder',
            'target_name' => implode(',', $ids),
            'description' => $isRecycle ? '文件夹移入回收站' : '永久删除文件夹',
        ], function () use ($ids, $isRecycle, $shopId) {
            $folders = Folder::where('shop_id', $shopId)->whereIn('id', $ids)->get();
            $logs = [];

            foreach ($folders as $folder) {
                if ($isRecycle) {
                    $logs[] = [
                        'target_id'   => $folder->id,
                        'target_name' => $folder->name ?? '',
                        'old_values'  => ['recycle' => (int) $folder->recycle],
                        'new_values'  => ['recycle' => 1],
                    ];
                } else {
                    $logs[] = [
                        'target_id'   => $folder->id,
                        'target_name' => $folder->name ?? '',
                        'old_values'  => $this->folderLogSnapshot($folder),
                        'new_values'  => [],
                    ];
                }
            }

            if ($isRecycle) {
                // 文件夹及其子孙文件夹、内部附件移入回收站
                $this->moveFoldersToRecycle($ids, $shopId);
            } else {
                // 永久删除:文件夹及其子孙文件夹、内部附件(含物理文件)
                $this->permanentlyDeleteFolders($ids, $shopId);
            }

            return $logs;
        });

        return ApiResponse::success([], $isRecycle ? '已移入回收站' : '删除成功');
    }
}
