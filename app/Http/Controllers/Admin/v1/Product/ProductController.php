<?php

namespace App\Http\Controllers\Admin\v1\Product;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProductRequest;
use App\Http\Responses\ApiResponse;
use App\Models\Product\ProductDetail;
use App\Models\Product\ProductSku;
use App\Models\Product\ProductSkuSpecValue;
use App\Models\Product\ProductSpec;
use App\Models\Product\ProductSpecValue;
use App\Models\Product\ProductSpu;
use App\Models\Product\ProductSpuCategory;
use App\Services\ProductService;
use App\Traits\OperatorResourceTrait;
use App\Traits\RecordsOperationLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class ProductController extends Controller
{
    use OperatorResourceTrait, RecordsOperationLog;

    protected ProductService $productService;

    public function __construct(ProductService $productService)
    {
        $this->productService = $productService;
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        // 系统端返回 null，商家端返回所属店铺 ID
        $shopId = $this->resolveShopId($request);

        $limit   = $request->input('limit', 10);
        $categoryIds = $request->input('category_ids', []);

        $keyword = trim($request->input('keyword', ''));
        // 是否查看回收站商品
        $showTrashed = (int) $request->input('show_trashed', 0);
        // 状态：0 草稿 / 1 上架 / 2 下架，空表示全部（不能用 (int) 默认 null，否则不传会变成 0）
        $status = $request->input('status');
        $order_by = $request->input('order_by', null);
        // 审核状态：0 待审核 / 1 审核通过 / 2 审核拒绝，空表示全部
        $auditStatus = $request->input('audit_status');
        // 标识是否为审核页面
        $isAuditPage = (int) $request->input('is_audit_page', 0);

        $query = ProductSpu::query()
            ->when($showTrashed, fn($query) => $query->onlyTrashed())
            // 系统端 $shopId 为 null 时不加店铺条件，查询全部商品；商家端仅查本店铺
            ->when($shopId, fn($query) => $query->where('shop_id', $shopId))
            // 同时预加载平台与商家两组操作人关系，输出时由 withOperatorResources 按 shop_id 选择
            ->with('brand', 'creator', 'shopCreator', 'updater', 'shopUpdater', 'auditor', 'categories')
            // 排序：非审核页按 sort 升序，sort 一致时按提交时间倒序；审核页直接按提交时间倒序
            ->when($isAuditPage === 0, function ($query) {
                // 提交时间取 updated_at（最近一次保存/提交审核时间）
                $query->orderBy('sort')->orderByDesc('updated_at');
            }, function ($query) {
                $query->orderByDesc('updated_at');
            });

        // 状态筛选：0 也有意义，用 filled() 判断是否传值
        if ($request->filled('status')) {
            $query->where('status', (int) $status);
        }
        // 审核状态筛选：0 也有意义，用 filled() 判断是否传值
        if ($request->filled('audit_status')) {
            $query->where('audit_status', (int) $auditStatus);
        }

        if ($categoryIds) {
            $query->whereHas('categories', fn($q) => $q->whereIn('product_spu_category.category_id', $categoryIds));
        }

        if ($order_by) {
            // 格式：字段:方向，如 created_at:desc
            [$field, $direction] = array_pad(explode(':', $order_by, 2), 2, '');
            // 转小写
            $direction = strtolower($direction) === 'asc' ? 'asc' : 'desc';

            if (in_array($field, ['id', 'sort', 'status', 'created_at', 'updated_at'], true)) {
                // 移出现有排序,重新排序
                $query->reorder($field, $direction);
            }
        }

        if ($keyword) {
            $query->where(function ($q) use ($keyword) {
                $q->where('product_name', 'like', '%' . $keyword . '%')
                    ->orWhere('spu_code', 'like', '%' . $keyword . '%');
            });
        }
        $products = $query->paginate($limit);

        $data = $this->withOperatorResources($products->items());

        // 统计基础查询：与列表保持一致，系统端（$shopId 为 null）统计全部，商家端仅统计本店铺
        $countQuery = fn() => ProductSpu::query()->when($shopId, fn($query) => $query->where('shop_id', $shopId));

        // 各状态数量同级
        $counts = [
            'draft'    => $countQuery()->where('status', 0)->count(),
            'on_sale'  => $countQuery()->where('status', 1)->count(),
            'off_sale' => $countQuery()->where('status', 2)->count(),
            'trashed'  => $countQuery()->onlyTrashed()->count(),
            // 审核状态数量（审核商品页分页签使用）
            'pending'  => $countQuery()->where('audit_status', 0)->count(),
            'approved' => $countQuery()->where('audit_status', 1)->count(),
            'rejected' => $countQuery()->where('audit_status', 2)->count(),
            'revoked'  => $countQuery()->where('audit_status', 3)->count(),
        ];
        return ApiResponse::success([
            'data'  => $data,
            'page'  => $products->currentPage(),
            'total' => $products->total(),
            'counts' => $counts,
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(ProductRequest $request)
    {
        // 系统端返回 null，商家端返回所属店铺 ID
        $shopId = $this->resolveShopId($request);

        $this->transactionWithLog([
            'module'      => 'product',
            'action'      => 'create',
            'target_type' => 'product_spu',
            'description' => '添加商品',
        ], function () use ($request, $shopId) {
            $spu = $this->productService->saveProduct($request->validated(), $shopId);

            return [[
                'target_id'   => $spu->id,
                'target_name' => $spu->product_name,
                'new_values'  => $this->productSnapshot($spu, 50),
            ]];
        });

        return ApiResponse::success([]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(ProductRequest $request, string $id)
    {
        // 系统端返回 null，商家端返回所属店铺 ID
        $shopId = $this->resolveShopId($request);
        // 更新前查询旧商品，用于生成变更前快照
        $oldProduct = ProductSpu::with(['categories', 'detail', 'specs.values', 'skus'])->find($id);

        $this->transactionWithLog([
            'module'      => 'product',
            'action'      => 'update',
            'target_type' => 'product_spu',
            'target_id'   => $id,
            'target_name' => $oldProduct?->product_name ?? '',
            'description' => '更新商品',
        ], function () use ($request, $id, $oldProduct, $shopId) {
            $oldValues = $oldProduct ? $this->productSnapshot($oldProduct) : [];
            $spu = $this->productService->saveProduct($request->validated(), $shopId, $id);
            $newValues = $this->productSnapshot($spu);

            // 只保留发生变化的 SKU，避免修改单个 SKU 时把全部 SKU 写入日志
            [$oldValues, $newValues] = $this->filterChangedSkus($oldValues, $newValues);

            return [[
                'target_name' => $spu->product_name,
                'old_values'  => $oldValues,
                'new_values'  => $newValues,
            ]];
        });

        return ApiResponse::success([]);
    }

    /**
     * 删除商品
     */
    public function destroy(Request $request)
    {
        $validated = $request->validate([
            'ids' => ['required', 'string'],
        ]);

        // 彻底删除
        $forceDelete = $request->input('force_delete', 0);

        $ids = $this->parseIds($validated['ids']);

        if ($ids === []) {
            return ApiResponse::error('参数错误');
        }

        $uniqueIds = array_values(array_unique($ids));

        // 删除前查询商品，用于记录删除快照
        $this->transactionWithLog([
            'module'      => 'product',
            'action'      => 'destroy',
            'target_type' => 'product_spu',
            'description' => $forceDelete ? '彻底删除商品' : '删除商品（移入回收站）',
        ], function () use ($uniqueIds, $forceDelete) {
            $products = ProductSpu::withTrashed()->whereIn('id', $uniqueIds)->get();
            $logs = [];

            foreach ($products as $product) {
                $logs[] = [
                    'target_id'   => $product->id,
                    'target_name' => $product->product_name ?? '',
                    'old_values'  => $this->productBaseSnapshot($product),
                    'new_values'  => [],
                ];
            }

            if ($forceDelete) {
                // 彻底删除
                ProductSpu::whereIn('id', $uniqueIds)->forceDelete();

                // 删除关联
                ProductDetail::where('owner_type', 'spu')->whereIn('owner_id', $uniqueIds)->delete();
                ProductSku::whereIn('spu_id', $uniqueIds)->delete();
                ProductSkuSpecValue::whereIn('sku_id', $uniqueIds)->delete();
                ProductSpec::whereIn('spu_id', $uniqueIds)->delete();
                ProductSpecValue::whereIn('spu_id', $uniqueIds)->delete();
                ProductSpuCategory::whereIn('spu_id', $uniqueIds)->delete();
            } else {
                // 软删除：先把状态改为下架(2)，再执行软删除（写入 deleted_at）
                ProductSpu::whereIn('id', $uniqueIds)->update(['status' => 2]);
                ProductSpu::whereIn('id', $uniqueIds)->delete();
            }

            return $logs;
        });

        return ApiResponse::success([], '删除成功');
    }

    /**
     * 恢复商品
     */
    public function restore(Request $request)
    {
        $request->validate([
            'ids' => 'required|string',
        ], [
            'ids.required' => 'ID不能为空',
        ]);
        $ids = $this->parseIds($request->input('ids'));

        if ($ids === []) {
            return ApiResponse::error('参数错误');
        }

        $this->transactionWithLog([
            'module'      => 'product',
            'action'      => 'restore',
            'target_type' => 'product_spu',
            'target_name' => implode(',', $ids),
            'description' => '恢复商品',
        ], function () use ($ids) {
            $products = ProductSpu::withTrashed()->whereIn('id', $ids)->get();
            $logs = [];

            foreach ($products as $product) {
                $logs[] = [
                    'target_id'   => $product->id,
                    'target_name' => $product->product_name ?? '',
                    'old_values'  => [
                        'deleted_at' => $product->deleted_at?->format('Y-m-d H:i:s'),
                        'status'     => (int) $product->status,
                    ],
                    'new_values'  => [
                        'deleted_at' => null,
                        'status'     => (int) $product->status,
                    ],
                ];
            }

            ProductSpu::withTrashed()->whereIn('id', $ids)->restore();

            return $logs;
        });

        return ApiResponse::success([], '恢复成功');
    }

    /**
     * 详情
     */
    public function show(string $id)
    {
        $product = $this->productService->getProductDetail($id);
        if (!$product) {
            return ApiResponse::success(null);
        }

        // 统一把 creator / updater 转为平台用户或商家账号资源返回
        return ApiResponse::success($this->withOperatorResources([$product])->first());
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
        // 仅当表存在 updated_by 字段时才写入
        if (Schema::hasColumn((new ProductSpu)->getTable(), 'updated_by')) {
            $data['updated_by'] = $request->user()->id;
        }

        $updated = 0;

        $this->transactionWithLog([
            'module'      => 'product',
            'action'      => 'updateStatus',
            'target_type' => 'product_spu',
            'target_name' => implode(',', $ids),
            'description' => '更新商品状态',
        ], function () use ($ids, $data, &$updated) {
            // 更新前记录每条旧状态，用于生成变更前后差异
            $oldStatusMap = ProductSpu::whereIn('id', $ids)->pluck('status', 'id')->all();
            $updated = ProductSpu::whereIn('id', $ids)->update($data);

            if ($updated === 0) {
                return [];
            }

            $logs = [];
            $products = ProductSpu::whereIn('id', $ids)->get();
            foreach ($products as $product) {
                if (!array_key_exists($product->id, $oldStatusMap)) {
                    continue;
                }

                $logs[] = [
                    'target_id'   => $product->id,
                    'target_name' => $product->product_name ?? '',
                    'old_values'  => ['status' => (int) $oldStatusMap[$product->id]],
                    'new_values'  => ['status' => (int) $product->status],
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
     * 批量编辑分类
     */
    public function updateCategory(Request $request)
    {
        $ids = $request->input('ids');
        $categoryIds = $request->input('category_ids', []);
        // 判断覆盖还是追加
        $isOverride = $request->input('is_override', 0);

        $categoryIds = array_map('intval', (array) $categoryIds);

        $this->transactionWithLog([
            'module'      => 'product',
            'action'      => 'update',
            'target_type' => 'product_spu',
            'target_name' => is_array($ids) ? implode(',', $ids) : (string) $ids,
            'description' => $isOverride ? '批量覆盖商品分类' : '批量追加商品分类',
        ], function () use ($ids, $categoryIds, $isOverride) {
            $products = ProductSpu::with('categories')->whereIn('id', (array) $ids)->get();
            $logs = [];

            foreach ($products as $product) {
                // 记录变更前分类ID
                $oldCategoryIds = $product->categories->pluck('id')->map(fn($id) => (int) $id)->values()->all();

                if ($isOverride) {
                    // 覆盖
                    $product->categories()->sync($categoryIds);
                } else {
                    // 追加 & 去重
                    $product->categories()->syncWithoutDetaching($categoryIds);
                }

                $product->load('categories');
                $newCategoryIds = $product->categories->pluck('id')->map(fn($id) => (int) $id)->values()->all();

                $logs[] = [
                    'target_id'   => $product->id,
                    'target_name' => $product->product_name ?? '',
                    'old_values'  => ['category_ids' => $oldCategoryIds],
                    'new_values'  => ['category_ids' => $newCategoryIds],
                ];
            }

            return $logs;
        });

        return ApiResponse::success([], '编辑成功');
    }

    /** 后台审核商品 */
    public function audit(Request $request)
    {
        $validated = $request->validate([
            'ids'          => 'required|string',
            'audit_status' => 'required|integer|in:1,2,3',
            'audit_remark' => 'nullable|string|max:255',
        ]);

        $ids = $this->parseIds($request->ids);
        if ($ids === []) {
            return ApiResponse::error('参数错误');
        }

        $auditStatus = (int) $validated['audit_status'];
        $auditRemark = trim((string) ($validated['audit_remark'] ?? ''));

        // 拒绝或撤销审核必须填写审核备注，通过时可留空
        if (in_array($auditStatus, [2, 3], true) && $auditRemark === '') {
            return ApiResponse::error('拒绝或撤销审核时请填写审核备注');
        }

        $data = [
            'audit_status' => $auditStatus,
            'audit_remark' => $auditRemark,
            'auditor_id'   => $request->user()->id,
            'audited_at'   => now(),
        ];

        $updated = 0;

        $this->transactionWithLog([
            'module'      => 'product',
            'action'      => 'audit',
            'target_type' => 'product_spu',
            'target_name' => implode(',', $ids),
            'description' => $auditStatus === 1 ? '审核通过商品' : ($auditStatus === 2 ? '拒绝审核商品' : '撤销审核商品'),
        ], function () use ($ids, $data, &$updated) {
            // 更新前按 ID 建立索引，记录旧数据
            $oldProducts = ProductSpu::whereIn('id', $ids)->get()->keyBy('id');
            $updated = ProductSpu::whereIn('id', $ids)->update($data);

            if ($updated === 0) {
                return [];
            }

            $logs = [];
            $products = ProductSpu::whereIn('id', $ids)->get();
            foreach ($products as $product) {
                $old = $oldProducts->get($product->id);
                if (!$old) {
                    continue;
                }

                $logs[] = [
                    'target_id'   => $product->id,
                    'target_name' => $product->product_name ?? '',
                    'old_values'  => [
                        'audit_status' => (int) $old->audit_status,
                        'audit_remark' => $old->audit_remark ?? '',
                        'auditor_id'   => $old->auditor_id,
                    ],
                    'new_values'  => [
                        'audit_status' => (int) $product->audit_status,
                        'audit_remark' => $product->audit_remark ?? '',
                        'auditor_id'   => $product->auditor_id,
                    ],
                ];
            }

            return $logs;
        });

        if ($updated === 0) {
            return ApiResponse::error('更新失败');
        }

        return ApiResponse::success([]);
    }

    /**
     * 商品日志快照：避免写入详情 HTML、规格图片、完整 SKU 数据等高体积内容
     *
     * @param  int  $skuLimit  日志中最多保留的 SKU 条数，0 表示不限制（更新时仅用于比对后筛选变化的 SKU）
     */
    private function productSnapshot(ProductSpu $spu, int $skuLimit = 0): array
    {
        $spu->loadMissing(['categories', 'detail', 'specs.values', 'skus']);
        $skus = $skuLimit > 0 ? $spu->skus->take($skuLimit) : $spu->skus;

        return [
            'product_name'              => $spu->product_name,
            'product_short_name'        => $spu->product_short_name,
            'product_description'       => $spu->product_description,
            'brand_id'                  => (int) $spu->brand_id,
            'spec_template_id'          => (int) $spu->spec_template_id,
            'status'                    => (int) $spu->status,
            'sort'                      => (int) $spu->sort,
            'video_url'                 => $spu->video_url,
            'video_cover_url'           => $spu->video_cover_url,
            // 轮播图只记录数量，不记录图片地址
            'slider_image_count'        => count((array) $spu->slider_images),
            'category_ids'              => $spu->categories->pluck('id')->map(fn($id) => (int) $id)->values()->all(),
            // 详情 HTML 可能非常大，仅记录是否存在及长度
            'detail_html_length'        => $spu->detail ? mb_strlen((string) $spu->detail->detail_html) : 0,
            'mobile_detail_html_length' => $spu->detail ? mb_strlen((string) $spu->detail->mobile_detail_html) : 0,
            // 规格只记录规格项与规格值文本，不记录规格图片
            'specs' => $spu->specs->map(fn(ProductSpec $spec) => [
                'name'   => $spec->name,
                'values' => $spec->values->pluck('value')->values()->all(),
            ])->values()->all(),
            // SKU 只记录核心字段
            'sku_count' => $spu->skus->count(),
            'skus'      => $skus->map(fn(ProductSku $sku) => [
                'id'         => $sku->id,
                'name'       => $sku->name,
                'sale_price' => $sku->sale_price,
                'stock'      => (int) $sku->stock,
                'is_default' => (int) $sku->is_default,
                'status'     => (int) $sku->status,
            ])->values()->all(),
        ];
    }

    /**
     * 筛选发生变化的 SKU，日志中只保留新增、删除或字段变更的 SKU
     */
    private function filterChangedSkus(array $oldValues, array $newValues): array
    {
        $oldSkus = collect($oldValues['skus'] ?? [])->keyBy('id');
        $newSkus = collect($newValues['skus'] ?? [])->keyBy('id');

        $changedOld = [];
        $changedNew = [];

        foreach ($newSkus as $id => $newSku) {
            $oldSku = $oldSkus->get($id);
            if ($oldSku === null) {
                // 新增 SKU
                $changedNew[] = $newSku;
                continue;
            }

            if ($oldSku != $newSku) {
                $changedOld[] = $oldSku;
                $changedNew[] = $newSku;
            }
        }

        // 被移除的 SKU
        foreach ($oldSkus as $id => $oldSku) {
            if (!$newSkus->has($id)) {
                $changedOld[] = $oldSku;
            }
        }

        if ($changedOld === [] && $changedNew === []) {
            unset($oldValues['skus'], $newValues['skus']);
        } else {
            $oldValues['skus'] = array_values($changedOld);
            $newValues['skus'] = array_values($changedNew);
        }

        return [$oldValues, $newValues];
    }

    /**
     * 商品基础快照（删除等场景使用，避免加载大量关联）
     */
    private function productBaseSnapshot(ProductSpu $spu): array
    {
        return [
            'product_name' => $spu->product_name,
            'spu_code'     => $spu->spu_code,
            'status'       => (int) $spu->status,
            'brand_id'     => (int) $spu->brand_id,
            'sort'         => (int) $spu->sort,
        ];
    }
}
