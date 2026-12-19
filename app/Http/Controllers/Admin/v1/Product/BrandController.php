<?php

namespace App\Http\Controllers\Admin\v1\Product;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Product\ProductBrand;
use App\Traits\RecordsOperationLog;
use Illuminate\Http\Request;

class BrandController extends Controller
{
    use RecordsOperationLog;

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $brands = ProductBrand::query()->paginate($request->input('limit', 10));
        return ApiResponse::success([
            'data' => $brands->items(),
            'page' => $brands->currentPage(),
            'total' => $brands->total(),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $data = $this->validateData($request);

        $this->transactionWithLog([
            'module'      => 'brand',
            'action'      => 'create',
            'target_type' => 'product_brand',
            'target_name' => $data['name'],
            'description' => '添加品牌',
        ], function () use ($data) {
            $brand = ProductBrand::create($data);

            return [[
                'target_id'  => $brand->id,
                'new_values' => $this->brandSnapshot($brand),
            ]];
        });

        return ApiResponse::success([], '添加成功');
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $data = $this->validateData($request);
        $brand = ProductBrand::query()->find($id);
        if (!$brand) {
            return ApiResponse::error('数据不存在');
        }

        $this->transactionWithLog([
            'module'      => 'brand',
            'action'      => 'update',
            'target_type' => 'product_brand',
            'target_id'   => $brand->id,
            'target_name' => $brand->name ?? '',
            'description' => '更新品牌',
        ], function () use ($brand, $data) {
            $oldValues = $this->brandSnapshot($brand);
            $brand->update($data);

            return [[
                'old_values' => $oldValues,
                'new_values' => $this->brandSnapshot($brand),
            ]];
        });

        return ApiResponse::success([], '更新成功');
    }

    /**
     * 删除品牌（支持逗号分隔批量删除）
     */
    public function destroy(Request $request)
    {
        $request->validate([
            'ids' => 'required|string',
        ], [
            'ids.required' => 'ID不能为空',
        ]);

        $ids = $this->parseIds($request->ids);
        if ($ids === []) {
            return ApiResponse::error('参数错误');
        }

        $this->transactionWithLog([
            'module'      => 'brand',
            'action'      => 'destroy',
            'target_type' => 'product_brand',
            'target_name' => implode(',', $ids),
            'description' => '删除品牌',
        ], function () use ($ids) {
            $brands = ProductBrand::whereIn('id', $ids)->get();
            $logs = [];

            foreach ($brands as $brand) {
                // 先取删除前快照，再立即删除
                $logs[] = [
                    'target_id'   => $brand->id,
                    'target_name' => $brand->name ?? '',
                    'old_values'  => $this->brandSnapshot($brand),
                    'new_values'  => [],
                ];

                $brand->delete();
            }

            return $logs;
        });

        return ApiResponse::success([], '删除成功');
    }

    /**
     * 编辑状态
     */
    public function updateStatus(Request $request)
    {
        $request->validate([
            'ids' => 'required|string',
            'status' => 'required|integer',
        ], [
            'ids.required' => 'ID不能为空',
            'status.required' => '状态不能为空',
            'status.integer' => '状态必须为整数',
        ]);

        $ids = $this->parseIds($request->ids);
        if ($ids === []) {
            return ApiResponse::error('参数错误');
        }

        $data = ['status' => (int) $request->status];

        $updated = 0;

        $this->transactionWithLog([
            'module'      => 'brand',
            'action'      => 'updateStatus',
            'target_type' => 'product_brand',
            'target_name' => implode(',', $ids),
            'description' => '更新品牌状态',
        ], function () use ($ids, $data, &$updated) {
            // 更新前记录每条旧状态，用于生成变更前后差异
            $oldStatusMap = ProductBrand::whereIn('id', $ids)->pluck('status', 'id')->all();
            $updated = ProductBrand::whereIn('id', $ids)->update($data);

            if ($updated === 0) {
                return [];
            }

            $logs = [];
            $brands = ProductBrand::whereIn('id', $ids)->get();
            foreach ($brands as $brand) {
                if (!array_key_exists($brand->id, $oldStatusMap)) {
                    continue;
                }

                $logs[] = [
                    'target_id'   => $brand->id,
                    'target_name' => $brand->name ?? '',
                    'old_values'  => ['status' => (int) $oldStatusMap[$brand->id]],
                    'new_values'  => ['status' => (int) $brand->status],
                ];
            }

            return $logs;
        });

        if ($updated === 0) {
            return ApiResponse::error('更新失败');
        }

        return ApiResponse::success([], '更新成功');
    }

    /**
     * 品牌日志快照
     */
    private function brandSnapshot(ProductBrand $brand): array
    {
        return [
            'name'   => $brand->name,
            'logo'   => $brand->logo,
            'sort'   => (int) $brand->sort,
            'status' => (int) $brand->status,
        ];
    }

    /**
     * 校验并格式化请求数据
     */
    private function validateData(Request $request): array
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'logo' => 'nullable|string|max:255',
            'sort' => 'nullable|integer',
            'status' => 'nullable|integer',
        ], [
            'name.required' => '品牌名称不能为空',
            'name.max' => '品牌名称不能超过100个字符',
            'logo.string' => 'logo必须为字符串',
            'logo.max' => 'logo不能超过255个字符',
            'sort.integer' => '排序值必须为整数',
            'status.integer' => '状态必须为整数',
        ]);

        return [
            'name' => $data['name'],
            'logo' => $data['logo'] ?? '',
            'sort' => (int) ($data['sort'] ?? 0),
            'status' => (int) ($data['status'] ?? 0),
        ];
    }
}
