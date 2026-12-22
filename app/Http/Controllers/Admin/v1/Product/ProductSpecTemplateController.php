<?php

namespace App\Http\Controllers\Admin\v1\Product;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Http\Responses\ApiResponse;
use App\Models\Product\ProductSpecTemplate;
use App\Traits\RecordsOperationLog;
use Illuminate\Http\Request;

class ProductSpecTemplateController extends Controller
{
    use RecordsOperationLog;

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        // 系统端返回 null，商家端返回所属店铺 ID
        $shopId = $this->resolveShopId($request);
        $keyword = trim($request->input('keyword', ""));

        $templates = ProductSpecTemplate::query()->with(['creator', 'updater'])
            ->where('shop_id', $shopId)
            ->when($keyword, function ($query) use ($keyword) {
                $query->where(function ($q) use ($keyword) {
                    $q->where('name', 'like', "%{$keyword}%")->orWhere('spec_json', 'like', "%{$keyword}%");
                });
            })->paginate($request->input('limit', 10));

        $data = collect($templates->items())->map(function ($item) {
            $arr = $item->toArray();
            $arr['creator'] = $item->creator ? new UserResource($item->creator) : null;
            $arr['updater'] = $item->updater ? new UserResource($item->updater) : null;
            return $arr;
        });

        return ApiResponse::success([
            'data' => $data,
            'page' => $templates->currentPage(),
            'total' => $templates->total(),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $shopId = $this->resolveShopId($request);

        $data = $this->validateData($request);
        $data['shop_id'] = $shopId;
        $data['created_by'] = $request->user()->id;

        $this->transactionWithLog([
            'module'      => 'spec-template',
            'action'      => 'create',
            'target_type' => 'product_spec_template',
            'target_name' => $data['name'],
            'description' => '添加规格模板',
        ], function () use ($data) {
            $template = ProductSpecTemplate::create($data);

            return [[
                'target_id'  => $template->id,
                'new_values' => $this->templateSnapshot($template),
            ]];
        });

        return ApiResponse::success([], '添加成功');
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $shopId = $this->resolveShopId($request);

        $data = $this->validateData($request);
        $data['shop_id'] = $shopId;
        $template = ProductSpecTemplate::where('shop_id', $shopId)->find($id);
        if (!$template) {
            return ApiResponse::error('数据不存在');
        }

        $this->transactionWithLog([
            'module'      => 'spec-template',
            'action'      => 'update',
            'target_type' => 'product_spec_template',
            'target_id'   => $template->id,
            'target_name' => $template->name ?? '',
            'description' => '更新规格模板',
        ], function () use ($template, $data) {
            $oldValues = $this->templateSnapshot($template);
            $template->update($data);

            return [[
                'old_values' => $oldValues,
                'new_values' => $this->templateSnapshot($template),
            ]];
        });

        return ApiResponse::success([], '更新成功');
    }

    /**
     * 删除规格模板（支持逗号分隔批量删除）
     */
    public function destroy(Request $request)
    {
        $shopId = $this->resolveShopId($request);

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
            'module'      => 'spec-template',
            'action'      => 'destroy',
            'target_type' => 'product_spec_template',
            'target_name' => implode(',', $ids),
            'description' => '删除规格模板',
        ], function () use ($ids, $shopId) {
            $templates = ProductSpecTemplate::where('shop_id', $shopId)->whereIn('id', $ids)->get();
            $logs = [];

            foreach ($templates as $template) {
                // 先取删除前快照，再立即删除
                $logs[] = [
                    'target_id'   => $template->id,
                    'target_name' => $template->name ?? '',
                    'old_values'  => $this->templateSnapshot($template),
                    'new_values'  => [],
                ];

                $template->delete();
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
        $shopId = $this->resolveShopId($request);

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
        $data['updated_by'] = $request->user()->id;

        $updated = 0;

        $this->transactionWithLog([
            'module'      => 'spec-template',
            'action'      => 'updateStatus',
            'target_type' => 'product_spec_template',
            'target_name' => implode(',', $ids),
            'description' => '更新规格模板状态',
        ], function () use ($ids, $data, &$updated, $shopId) {
            // 更新前记录每条旧状态，用于生成变更前后差异
            $oldStatusMap = ProductSpecTemplate::where('shop_id', $shopId)->whereIn('id', $ids)->pluck('status', 'id')->all();
            $updated = ProductSpecTemplate::where('shop_id', $shopId)->whereIn('id', $ids)->update($data);

            if ($updated === 0) {
                return [];
            }

            $logs = [];
            $templates = ProductSpecTemplate::where('shop_id', $shopId)->whereIn('id', $ids)->get();
            foreach ($templates as $template) {
                if (!array_key_exists($template->id, $oldStatusMap)) {
                    continue;
                }

                $logs[] = [
                    'target_id'   => $template->id,
                    'target_name' => $template->name ?? '',
                    'old_values'  => ['status' => (int) $oldStatusMap[$template->id]],
                    'new_values'  => ['status' => (int) $template->status],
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
     * 规格模板日志快照（只记录规格数量，不把 spec_json 完整写入日志）
     */
    private function templateSnapshot(ProductSpecTemplate $template): array
    {
        return [
            'name'       => $template->name,
            'sort'       => (int) $template->sort,
            'status'     => (int) $template->status,
            'spec_count' => count($template->spec_json ?? []),
        ];
    }

    /**
     * 校验并格式化请求数据
     */
    private function validateData(Request $request): array
    {


        $data = $request->validate([
            'name' => 'required|string|max:100',
            'spec_json' => 'nullable|array',
            'sort' => 'nullable|integer',
            'status' => 'nullable|integer',
        ], [
            'name.required' => '规格模板名称不能为空',
            'name.max' => '规格模板名称不能超过100个字符',
            'spec_json.array' => '规格JSON必须为数组',
            'sort.integer' => '排序值必须为整数',
            'status.integer' => '状态必须为整数',
        ]);

        return [
            'name'       => $data['name'],
            'spec_json'  => $data['spec_json'] ?? [],
            'sort'       => (int) ($data['sort'] ?? 0),
            'status'     => (int) ($data['status'] ?? 0),
            'updated_by' => $request->user()->id,
        ];
    }
}
