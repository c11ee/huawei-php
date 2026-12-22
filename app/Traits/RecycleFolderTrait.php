<?php

namespace App\Traits;

use App\Models\Attachment\Attachment;
use App\Models\Attachment\Folder;
use Illuminate\Support\Facades\Storage;

trait RecycleFolderTrait
{
    /**
     * 获取文件夹及其所有子孙文件夹 id
     */
    protected function folderIdsWithDescendants(array $ids, int $shopId): array
    {
        $result = $ids;
        $current = $ids;

        while ($current !== []) {
            $children = Folder::where('shop_id', $shopId)->whereIn('parent_id', $current)
                ->whereNotIn('id', $result)
                ->pluck('id')
                ->toArray();
            $result = array_merge($result, $children);
            $current = $children;
        }

        return $result;
    }

    /**
     * 将文件夹及其子孙文件夹、内部附件移入回收站
     */
    protected function moveFoldersToRecycle(array $folderIds, int $shopId): void
    {
        $allFolderIds = $this->folderIdsWithDescendants($folderIds, $shopId);

        Folder::where('shop_id', $shopId)->whereIn('id', $allFolderIds)->update(['recycle' => 1]);
        Attachment::where('shop_id', $shopId)->whereIn('folder_id', $allFolderIds)->update(['recycle' => 1]);
    }

    /**
     * 将文件夹及其子孙文件夹、内部附件从回收站还原
     */
    protected function restoreFolders(array $folderIds, int $shopId): void
    {
        $allFolderIds = $this->folderIdsWithDescendants($folderIds, $shopId);

        Folder::where('shop_id', $shopId)->whereIn('id', $allFolderIds)->update(['recycle' => 0]);
        Attachment::where('shop_id', $shopId)->whereIn('folder_id', $allFolderIds)->update(['recycle' => 0]);
    }

    /**
     * 永久删除文件夹及其子孙文件夹、内部附件(含物理文件)
     */
    protected function permanentlyDeleteFolders(array $folderIds, int $shopId): void
    {
        $allFolderIds = $this->folderIdsWithDescendants($folderIds, $shopId);

        $attachments = Attachment::where('shop_id', $shopId)->whereIn('folder_id', $allFolderIds)->get();
        foreach ($attachments as $attachment) {
            Storage::disk('public')->delete($attachment->file_path);
        }
        Attachment::where('shop_id', $shopId)->whereIn('folder_id', $allFolderIds)->delete();
        Folder::where('shop_id', $shopId)->whereIn('id', $allFolderIds)->delete();
    }

    /**
     * 文件夹日志快照（只保留目录结构核心字段）
     */
    protected function folderLogSnapshot(Folder $folder): array
    {
        return [
            'name'      => $folder->name,
            'parent_id' => (int) $folder->parent_id,
            'sort'      => (int) $folder->sort,
        ];
    }
}
