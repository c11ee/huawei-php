<?php

namespace App\Http\Controllers\Api\v1\Cart;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Cart\AppCartItem;
use App\Models\Product\ProductSku;
use App\Traits\RecordsOperationLog;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CartController extends Controller
{
    use RecordsOperationLog;
    /**
     * 获取购物车商品数量
     */
    public function count(Request $request)
    {
        $row = $request->user()->cartItems()
            ->selectRaw('COUNT(*) AS item_count, COALESCE(SUM(quantity), 0) AS total_quantity')
            ->first();
        return ApiResponse::success([
            'item_count'     => $row->item_count ?? 0,
            'total_quantity' => (int) $row->total_quantity ?? 0,
        ]);
    }

    public function index(Request $request)
    {
        // 预加载 SKU 规格与品牌，避免逐项懒加载；SPU 带软删除，保证商品删除后购物车仍能展示
        $cartItems = $request->user()->cartItems()
            ->with([
                'sku.specValues.spec',
                'sku.spu' => fn($q) => $q->withTrashed()->with('brand'),
            ])
            ->latest('id')
            ->get();

        // 按品牌分组；条目结构统一由 formatCartItem 组装
        $groups = $cartItems
            ->map(fn($item) => $this->formatCartItem($item))
            ->groupBy(fn($item) => $item['product']['brand_id'])
            ->map(function ($items, $brandId) {
                $first = $items->first()['product'];

                return [
                    'brand_id'   => (int) $brandId,
                    'brand_name' => $first['brand_name'],
                    'brand_logo' => $first['brand_logo'],
                    'item_count' => $items->count(),
                    'items'      => $items->values(),
                ];
            })
            ->values();

        return ApiResponse::success($groups);
    }

    /**
     * 添加购物车
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'sku_id'   => ['required', 'integer'],
            'quantity' => ['required', 'integer', 'min:1'],
        ]);

        $sku = ProductSku::with(['spu.brand', 'specValues.spec'])->findOrFail($validated['sku_id']);
        $spu = $sku->spu;

        // $spu 取不到说明 SPU 已软删除或物理删除
        if ($sku->status !== 1 || !$spu || $spu->status !== 1) {
            return ApiResponse::error('商品已下架');
        }

        // // 可用库存 = 总库存 - 已锁定
        // $available = max(0, $sku->stock - $sku->locked_stock);
        // if ($available === 0) {
        //     return ApiResponse::error('库存不足');
        // }

        // 单次加购数量不能超过可用库存
        // $quantity = min($validated['quantity'], $available);
        $quantity = $validated['quantity'];

        $snapshot = $this->buildSnapshot($sku);

        $this->transactionWithLog([
            'module'      => 'cart',
            'action'      => 'create',
            'target_type' => 'app_cart_item',
            'target_name' => $sku->name ?? '',
            'description' => '添加购物车',
        ], function () use ($request, $sku, $quantity, $snapshot) {
            $cartItem = $request->user()->cartItems()->where('sku_id', $sku->id)->first();

            if (!$cartItem) {
                try {
                    // user_id 由 hasMany 关联自动填充
                    $cartItem = $request->user()->cartItems()->create([
                        'sku_id'        => $sku->id,
                        'quantity'      => $quantity,
                        'is_checked'    => 1,
                        'snapshot_json' => $snapshot,
                    ]);

                    return [[
                        'target_id'  => $cartItem->id,
                        'target_name' => $this->cartItemName($cartItem),
                        'new_values' => $this->cartItemSnapshot($cartItem),
                    ]];
                } catch (QueryException $e) {
                    // 并发首次加购命中唯一索引 uk_user_sku: 记录已被另一请求创建, 转为下面的累加
                    $cartItem = $request->user()->cartItems()->where('sku_id', $sku->id)->first();

                    if (!$cartItem) {
                        throw $e;
                    }
                }
            }

            // 已在购物车: 累加数量并刷新快照(商品删除后展示的是最新数据)
            $oldValues = $this->cartItemSnapshot($cartItem);
            $newQuantity = (int) $cartItem->quantity + (int) $quantity;

            $request->user()->cartItems()
                ->where('sku_id', $sku->id)
                ->update([
                    'quantity'      => DB::raw('quantity + ' . (int) $quantity),
                    // Eloquent 的批量 update 不走模型 cast, 需手动转 JSON
                    'snapshot_json' => json_encode($snapshot),
                ]);

            return [[
                'action'      => 'update',
                'target_id'   => $cartItem->id,
                'target_name' => $this->cartItemName($cartItem),
                'description' => '更新购物车商品数量',
                'old_values'  => $oldValues,
                'new_values'  => [
                    'sku_id'     => (int) $cartItem->sku_id,
                    'quantity'   => $newQuantity,
                    'is_checked' => (int) $cartItem->is_checked,
                ],
            ]];
        });

        return ApiResponse::success([]);
    }

    /** 切换选中状态 */
    public function updateChecked(Request $request)
    {
        $validated = $request->validate([
            'is_checked' => ['required', 'integer', 'in:0,1'],
            'ids'        => ['required', 'string'],
        ]);

        $ids = $this->parseIds($validated['ids']);
        if ($ids === []) {
            return ApiResponse::error('参数错误');
        }

        $this->transactionWithLog([
            'module'      => 'cart',
            'action'      => 'update',
            'target_type' => 'app_cart_item',
            'target_name' => implode(',', $ids),
            'description' => '切换购物车选中状态',
        ], function () use ($request, $ids, $validated) {
            $items = $request->user()->cartItems()->whereIn('id', $ids)->get();
            $logs = [];

            foreach ($items as $item) {
                $logs[] = [
                    'target_id'   => $item->id,
                    'target_name' => $this->cartItemName($item),
                    'old_values'  => ['is_checked' => (int) $item->is_checked],
                    'new_values'  => ['is_checked' => (int) $validated['is_checked']],
                ];
            }

            $request->user()->cartItems()->whereIn('id', $ids)->update(['is_checked' => $validated['is_checked']]);

            return $logs;
        });

        return ApiResponse::success([]);
    }

    /** 编辑数量 */
    public function updateQuantity(Request $request, int $id)
    {
        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:1'],
        ]);
        $cartItem = $request->user()->cartItems()->with(['sku'])->findOrFail($id);
        $sku = $cartItem->sku;
        $spu = $sku->spu;

        if (!$sku) {
            return ApiResponse::error('商品不存在');
        }
        // $spu 取不到说明 SPU 已软删除或物理删除
        if ($sku->status !== 1 || !$spu || $spu->status !== 1) {
            return ApiResponse::error('商品已下架');
        }

        // 可用库存 = 总库存 - 已锁定
        $available = max(0, $sku->stock - $sku->locked_stock);
        if ($available === 0) {
            return ApiResponse::error('库存不足');
        }

        // 超出可用库存时截断, 数量未变化则不写库
        $quantity = min($validated['quantity'], $available);
        if ($quantity === $cartItem->quantity) {
            return ApiResponse::success([]);
        }

        $this->transactionWithLog([
            'module'      => 'cart',
            'action'      => 'update',
            'target_type' => 'app_cart_item',
            'target_id'   => $cartItem->id,
            'target_name' => $this->cartItemName($cartItem) ?: ($sku->name ?? ''),
            'description' => '修改购物车商品数量',
        ], function () use ($cartItem, $quantity) {
            $oldQuantity = (int) $cartItem->quantity;

            $cartItem->update(['quantity' => $quantity]);

            return [[
                'old_values' => ['quantity' => $oldQuantity],
                'new_values' => ['quantity' => (int) $cartItem->quantity],
            ]];
        });

        return ApiResponse::success([]);
    }

    /**
     * 切换规格
     * 目标 SKU 可能已在本用户购物车中, 此时不新增记录, 而是合并数量并删除当前项
     */
    public function updateSpec(Request $request)
    {
        $validated = $request->validate([
            'cart_id' => ['required', 'integer'],
            'sku_id'  => ['required', 'integer'],
        ]);

        $user     = $request->user();
        $cartItem = $user->cartItems()->findOrFail($validated['cart_id']);

        // 规格未变化, 直接返回当前数量
        if ((int) $cartItem->sku_id === (int) $validated['sku_id']) {
            return ApiResponse::success([
                'cart'     => $this->formatCartItem($cartItem),
                'merged'   => false,
            ]);
        }

        $sku = ProductSku::with(['spu.brand', 'specValues.spec'])->find($validated['sku_id']);
        $spu = $sku?->spu;

        if (!$sku || !$spu) {
            return ApiResponse::error('商品不存在');
        }

        // 只能在同一个 SPU 内切换规格; SKU 已删除时用快照里的 spu_id 兜底
        $snapshotSpuId = (int) (($cartItem->snapshot_json ?? [])['spu_id'] ?? 0);
        $currentSpuId  = (int) ($cartItem->sku?->spu_id ?? $snapshotSpuId);
        if ($currentSpuId && (int) $sku->spu_id !== $currentSpuId) {
            return ApiResponse::error('只能切换到同一商品的其它规格');
        }

        // $spu 取不到说明 SPU 已删除; 与加购一致, 下架或删除都不可切换
        if ($sku->status !== 1 || $spu->status !== 1) {
            return ApiResponse::error('商品已下架');
        }

        // // 可用库存 = 总库存 - 已锁定
        // $available = max(0, $sku->stock - $sku->locked_stock);
        // if ($available === 0) {
        //     return ApiResponse::error('库存不足');
        // }

        $snapshot = $this->buildSnapshot($sku);

        $result = null;

        $this->transactionWithLog([
            'module'      => 'cart',
            'action'      => 'update',
            'target_type' => 'app_cart_item',
            'target_id'   => $cartItem->id,
            'target_name' => $this->cartItemName($cartItem),
            'description' => '切换购物车规格',
        ], function () use ($user, $cartItem, $sku, $snapshot, &$result) {
            // 目标规格已在购物车: 合并数量后删除当前项
            $target = $user->cartItems()->where('sku_id', $sku->id)->lockForUpdate()->first();

            if ($target) {
                $oldValues = $this->cartItemSnapshot($target);
                $quantity = $target->quantity + $cartItem->quantity;
                $target->update(['quantity' => $quantity, 'snapshot_json' => $snapshot]);
                $cartItem->delete();

                $result = [$target, true];

                return [[
                    'target_id'   => $target->id,
                    'target_name' => $this->cartItemName($target),
                    'description' => '切换购物车规格（合并同规格数量）',
                    'old_values'  => $oldValues,
                    'new_values'  => $this->cartItemSnapshot($target),
                ]];
            }

            $oldValues = $this->cartItemSnapshot($cartItem);
            $quantity = $cartItem->quantity;
            $cartItem->update([
                'sku_id'        => $sku->id,
                'snapshot_json' => $snapshot,
            ]);
            // 上面读取 spu_id 时已缓存旧 sku 关联, 切换后需清掉, 保证 product 用新 SKU 组装
            $cartItem->unsetRelation('sku');

            $result = [$cartItem, false];

            return [[
                'target_id'   => $cartItem->id,
                'target_name' => $this->cartItemName($cartItem),
                'description' => '切换购物车规格',
                'old_values'  => $oldValues,
                'new_values'  => $this->cartItemSnapshot($cartItem),
            ]];
        });

        [$target, $merged] = $result;

        return ApiResponse::success([
            'cart'     => $this->formatCartItem($target),
            'merged'   => $merged,
        ]);
    }

    /** 删除购物车 */
    public function destroy(Request $request)
    {
        $validated = $request->validate([
            'ids' => ['required', 'string'],
        ]);
        $ids = $this->parseIds($validated['ids']);
        if ($ids === []) {
            return ApiResponse::error('参数错误');
        }

        $this->transactionWithLog([
            'module'      => 'cart',
            'action'      => 'destroy',
            'target_type' => 'app_cart_item',
            'target_name' => implode(',', $ids),
            'description' => '删除购物车商品',
        ], function () use ($request, $ids) {
            $items = $request->user()->cartItems()->whereIn('id', $ids)->get();
            $logs = [];

            foreach ($items as $item) {
                $logs[] = [
                    'target_id'   => $item->id,
                    'target_name' => $this->cartItemName($item),
                    'old_values'  => $this->cartItemSnapshot($item),
                    'new_values'  => [],
                ];
            }

            $request->user()->cartItems()->whereIn('id', $ids)->delete();

            return $logs;
        });

        return ApiResponse::success([]);
    }

    /** 购物车条目展示名称（取快照中的 SKU 名称） */
    private function cartItemName(AppCartItem $item): string
    {
        return (string) data_get($item->snapshot_json, 'sku_name', '') ?: ('SKU ' . $item->sku_id);
    }

    /** 购物车条目日志快照（不记录完整快照 JSON） */
    private function cartItemSnapshot(AppCartItem $item): array
    {
        return [
            'sku_id'     => (int) $item->sku_id,
            'quantity'   => (int) $item->quantity,
            'is_checked' => (int) $item->is_checked,
        ];
    }

    /** 组装与列表一致的购物车条目结构: 条目字段 + product 展示信息 */
    private function formatCartItem(AppCartItem $item): array
    {
        // 只补加载缺失的关联：列表已预加载，切换规格时按需加载
        $item->loadMissing([
            'sku.specValues.spec',
            'sku.spu' => fn($q) => $q->withTrashed()->with('brand'),
        ]);

        return $item->makeHidden(['sku', 'snapshot_json'])->toArray() + [
            'product' => $item->product,
        ];
    }

    /** 构建购物车商品快照, 商品被删除后用于兜底展示 */
    private function buildSnapshot(ProductSku $sku): array
    {
        $spu = $sku->spu;

        // 带图片的规格值：当前 SKU 绑定的规格值中，所属规格项 is_image_required = 1 的那一个
        $imageSpecValue = $sku->specValues->first(
            fn($specValue) => (int)($specValue->spec?->is_image_required ?? 0) === 1
        );
        // 对应规格值的图片
        $specImageUrl = $imageSpecValue?->image_url ?: '';

        return [
            'spu_id'             => $sku->spu_id,
            'spu_name'           => $spu->product_name ?? '',
            'product_short_name' => $spu->product_short_name ?? '',
            'sku_name'           => $sku->name,
            'image_url'          => $sku->image_url ?: $specImageUrl ?: ($spu->default_sku_image_url ?? ''),
            'sale_price'         => $sku->sale_price,
            'strike_price'       => $sku->strike_price,
            'sku_specs'          => $sku->sku_specs,
            'brand_id'           => $spu->brand_id ?? 0,
            'brand_name'         => $spu->brand?->name ?? '',
            'brand_logo'         => $spu->brand?->logo ?? '',
            'stock'              => $sku->stock,
        ];
    }
}
