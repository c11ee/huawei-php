<?php

namespace App\Http\Controllers\Admin\v1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Shop\ShopAdmin;
use App\Traits\RecordsOperationLog;
use Illuminate\Http\Request;

class ShopAdminController extends Controller
{
    use RecordsOperationLog;

    /** 店铺账号列表：主账号分页，子账号挂在主账号的 children 下 */
    public function index(Request $request)
    {
        $limit = $request->input('limit', 10);
        // 不传 status 表示查询全部状态
        $status = $request->input('status');
        $keyword = $request->input('keyword', '');

        // 只对主账号分页
        $query = ShopAdmin::query()->with(['shop'])
            ->whereNull('parent_id')
            ->when($status !== null && $status !== '', fn($query) => $query->where('status', (int) $status));

        if ($keyword) {
            // 外层查询已限定 parent_id IS NULL（只对主账号分页），
            // 这里用 where(闭包) 把整组 OR 条件用括号包起来，
            // 避免 OR 与上面的 status 条件互相干扰
            // （不加括号会变成：status = 1 OR username LIKE ...，status 条件实际失效）
            $query->where(function ($query) use ($keyword) {
                // 条件一：主账号自身命中关键词 —— 登录账号 / 联系电话 / 关联店铺名称
                $query->where('username', 'like', "%{$keyword}%")
                    ->orWhere('contact_phone', 'like', "%{$keyword}%")
                    ->orWhereHas('shop', fn($q) => $q->where('shop_name', 'like', "%{$keyword}%"))
                    /*
                     * 条件二：子账号命中关键词时，把它的主账号也查出来。
                     *
                     * 因为外层限制了 parent_id IS NULL，子账号本身不会出现在列表里，
                     * 所以这里换个思路：在 shop_admin 中找出「账号或手机号命中关键词」的子账号，
                     * 只取它们的 parent_id，再用 id IN (...) 匹配主账号 id。
                     *
                     * 子查询各字段含义：
                     *   select('parent_id')  只取所属主账号 id，交给外层 IN 使用
                     *   from('shop_admin')   直接查表，比走模型更轻量
                     *   whereNotNull(...)    排除主账号，只保留子账号
                     *   内层 where(...)      子账号自身的匹配条件（账号 / 联系电话）
                     *
                     * 用 whereIn 子查询而不是 join，是为了避免一个主账号匹配多个子账号时
                     * 产生重复行，导致分页 total 统计偏大。
                     *
                     * 命中后，该主账号名下的所有子账号会由下面的 children 查询统一补全。
                     */
                    ->orWhereIn('id', function ($q) use ($keyword) {
                        $q->select('parent_id')
                            ->from('shop_admin')
                            ->whereNotNull('parent_id')
                            ->where(function ($q) use ($keyword) {
                                $q->where('username', 'like', "%{$keyword}%")
                                    ->orWhere('contact_phone', 'like', "%{$keyword}%");
                            });
                    });
            });
        }

        $shopAdmins = $query->paginate($limit);

        // 当前页主账号的子账号，按 parent_id 分组
        $children = ShopAdmin::query()
            ->whereIn('parent_id', $shopAdmins->getCollection()->pluck('id'))
            ->get()
            ->groupBy('parent_id');

        $data = $shopAdmins->getCollection()->map(function (ShopAdmin $shopAdmin) use ($children) {
            $item = $shopAdmin->toArray();
            $item['children'] = $children->get($shopAdmin->id, collect())->toArray();

            return $item;
        });

        return ApiResponse::success([
            'data'  => $data,
            'page'  => $shopAdmins->currentPage(),
            'total' => $shopAdmins->total(),
        ]);
    }

    /** 添加子账号 */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'parent_id'     => 'required|integer|exists:shop_admin,id',
            'username'      => 'required|string|max:64|unique:shop_admin,username',
            'password'      => 'required|string|min:8|max:20',
            'contact_phone' => 'required|string|max:11|regex:/^1[3-9]\d{9}$/|unique:shop_admin,contact_phone',
        ]);

        $shopAdmin = null;

        $this->transactionWithLog([
            'module'      => 'shop',
            'action'      => 'create',
            'target_type' => 'shop_admin',
            'target_name' => $validated['username'],
            'description' => '添加店铺子账号',
        ], function () use ($validated, &$shopAdmin) {
            $shopAdmin = ShopAdmin::create($validated);
            $shopAdmin->refresh();

            return [[
                'target_id'  => $shopAdmin->id,
                'new_values' => $this->shopAdminSnapshot($shopAdmin),
            ]];
        });

        return ApiResponse::success($shopAdmin);
    }

    /**
     * 编辑状态
     */
    public function updateStatus(Request $request)
    {
        $request->validate([
            'ids' => 'required|string',
            // shop_admin.status 只定义了 0:禁用 1:正常，传入其他值不应落库
            'status' => 'required|integer|in:0,1',
        ], [
            'ids.required' => 'ID不能为空',
            'status.required' => '状态不能为空',
            'status.integer' => '状态必须为整数',
            'status.in' => '状态只能为0或1',
        ]);

        $ids = $this->parseIds($request->ids);
        if ($ids === []) {
            return ApiResponse::error('参数错误');
        }

        // 连同子账号一并更新状态
        $updateIds = [];
        foreach ($ids as $shopAdminId) {
            $updateIds = array_merge($updateIds, $this->descendantIds($shopAdminId));
        }
        $updateIds = array_values(array_unique($updateIds));

        $data = ['status' => (int) $request->status];

        $updated = 0;
        // 标记「记录均存在且状态已是目标值」的幂等场景，此时 MySQL 影响行数为 0，但不应算失败
        $unchanged = false;

        $this->transactionWithLog([
            'module'      => 'shop',
            'action'      => 'updateStatus',
            'target_type' => 'shop_admin',
            'target_name' => implode(',', $ids),
            'description' => '更新店铺账号状态',
        ], function () use ($updateIds, $data, &$updated, &$unchanged) {
            // 更新前记录每条旧状态，用于生成变更前后差异
            $oldStatusMap = ShopAdmin::whereIn('id', $updateIds)->pluck('status', 'id')->all();

            // 账号都不存在时保持 $updated=0，由外层返回「更新失败」
            if ($oldStatusMap === []) {
                return [];
            }

            // 只挑出状态需要变更的记录：既避免未变化行被写进日志，也让影响行数只统计真正变更的行
            $changedIds = [];
            foreach ($oldStatusMap as $id => $oldStatus) {
                if ((int) $oldStatus !== $data['status']) {
                    $changedIds[] = (int) $id;
                }
            }

            // 账号都存在但状态已是目标值：幂等成功，不更新也不写日志
            if ($changedIds === []) {
                $unchanged = true;

                return [];
            }

            $updated = ShopAdmin::whereIn('id', $changedIds)->update($data);

            if ($updated === 0) {
                return [];
            }

            $logs = [];
            $shopAdmins = ShopAdmin::whereIn('id', $changedIds)->get();
            foreach ($shopAdmins as $shopAdmin) {
                if (!array_key_exists($shopAdmin->id, $oldStatusMap)) {
                    continue;
                }

                $logs[] = [
                    'target_id'   => $shopAdmin->id,
                    'target_name' => $shopAdmin->username ?? '',
                    'old_values'  => ['status' => (int) $oldStatusMap[$shopAdmin->id]],
                    'new_values'  => ['status' => (int) $shopAdmin->status],
                ];
            }

            return $logs;
        });

        if ($updated === 0 && !$unchanged) {
            return ApiResponse::error('更新失败');
        }

        return ApiResponse::success([], '更新成功');
    }

    /**
     * 收集店铺账号自身及其所有子孙账号 ID
     */
    private function descendantIds(int $shopAdminId): array
    {
        $ids = [$shopAdminId];

        while (true) {
            $childIds = ShopAdmin::whereIn('parent_id', $ids)
                ->pluck('id')
                ->map(fn($id) => (int) $id)
                ->all();

            $newIds = array_values(array_diff($childIds, $ids));

            if ($newIds === []) {
                break;
            }

            $ids = array_merge($ids, $newIds);
        }

        return $ids;
    }

    /**
     * 店铺账号日志快照（不包含密码）
     */
    private function shopAdminSnapshot(ShopAdmin $shopAdmin): array
    {
        return [
            'parent_id'     => $shopAdmin->parent_id,
            'username'      => $shopAdmin->username,
            'contact_phone' => $shopAdmin->contact_phone,
            'status'        => (int) $shopAdmin->status,
        ];
    }
}
