<?php

namespace App\Http\Controllers\Api\v1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Shop\Shop;
use App\Models\Shop\ShopAdmin;
use App\Models\Shop\ShopApply;
use App\Traits\RecordsOperationLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ShopApplyController extends Controller
{
    use RecordsOperationLog;
    /** 提交申请(新建) */
    public function store(Request $request)
    {
        // 新建只允许创建, 避免通过新增接口携带 id 改写他人申请
        if ($request->filled('id')) {
            return ApiResponse::error('提交申请无需传入 id');
        }

        $startTime = microtime(true);
        $savedApply = null;
        $base = $this->applyLogBase('create', '提交店铺申请');

        try {
            $error = $this->saveApply($request, null, $savedApply);
        } catch (\Throwable $e) {
            $this->recordOperationFail($base, $e, $startTime);
            throw $e;
        }

        if ($error) {
            return ApiResponse::error($error);
        }

        $this->recordOperationLog(array_merge($base, [
            'target_id'   => $savedApply?->id,
            'target_name' => $savedApply?->shop_name ?? '',
            'new_values'  => $this->applySnapshot($savedApply),
            'duration_ms' => (int) round((microtime(true) - $startTime) * 1000),
        ]));

        return ApiResponse::success([]);
    }

    /** 用户撤销待审核的店铺申请 */
    public function cancel(Request $request)
    {
        $validated = $request->validate([
            'id' => 'required|integer',
        ]);

        $shopApply = ShopApply::where('id', $validated['id'])
            ->where('status', 0)
            ->first();

        if (!$shopApply) {
            return ApiResponse::error('没有可撤销的申请');
        }

        if ((int) $shopApply->user_id !== (int) $request->user()->id) {
            return ApiResponse::error('您没有权限撤销该店铺申请');
        }

        $this->transactionWithLog($this->applyLogBase('update', '撤销店铺申请'), function () use ($shopApply) {
            $oldStatus = (int) $shopApply->status;
            $shopApply->update(['status' => 3]);

            return [[
                'target_id'   => $shopApply->id,
                'target_name' => $shopApply->shop_name ?? '',
                'old_values'  => ['status' => $oldStatus],
                'new_values'  => ['status' => (int) $shopApply->status],
            ]];
        });

        return ApiResponse::success();
    }

    /** 编辑申请 (驳回/撤销后再次提交, 还是同个申请) */
    public function update(Request $request)
    {
        $validated = $request->validate([
            'id' => 'required|integer|min:1',
        ]);

        // 修改前先查旧申请，用于记录变更前快照
        $oldApply = ShopApply::where('id', $validated['id'])
            ->where('user_id', $request->user()->id)
            ->first();
        $oldValues = $this->applySnapshot($oldApply);

        $startTime = microtime(true);
        $savedApply = null;
        $base = $this->applyLogBase('update', '重新提交店铺申请');

        try {
            $error = $this->saveApply($request, (int) $validated['id'], $savedApply);
        } catch (\Throwable $e) {
            $this->recordOperationFail($base, $e, $startTime);
            throw $e;
        }

        if ($error) {
            return ApiResponse::error($error);
        }

        $this->recordOperationLog(array_merge($base, [
            'target_id'   => $savedApply?->id ?? $oldApply?->id,
            'target_name' => $savedApply?->shop_name ?? $oldApply?->shop_name ?? '',
            'old_values'  => $oldValues,
            'new_values'  => $this->applySnapshot($savedApply),
            'duration_ms' => (int) round((microtime(true) - $startTime) * 1000),
        ]));

        return ApiResponse::success([]);
    }

    /** 获取用户关联的店铺 */
    public function index(Request $request)
    {
        $limit = $request->input('limit', 10);

        $query = ShopApply::query()
            ->where('user_id', $request->user()->id)
            ->select([
                'id',
                'subject_type',
                'shop_name',
                'contact_phone',
                'apply_no',
                'user_id',
                'status',
                'audit_remark',
                'audited_at',
                'created_at',
                'updated_at'
            ]);

        // 分页
        $shopApplies = $query->paginate($limit);

        // 已开通店铺的申请(存在 shop_admin 即视为已开通), 前端据此隐藏“开通店铺”入口
        $activatedApplyIds = ShopAdmin::whereIn('apply_id', $shopApplies->getCollection()->pluck('id'))
            ->pluck('apply_id')
            ->all();

        // 遍历每一条，隐藏 append 的 city 字段
        $shopApplies->through(function ($item) use ($activatedApplyIds) {
            $item->makeHidden([
                'city',
                'city_name',
                'district',
                'district_name',
                'province',
                'province_name',
                'township_name'
            ]);
            $item->is_activated = in_array($item->id, $activatedApplyIds);

            return $item;
        });

        return ApiResponse::success([
            'data'  => $shopApplies->items(),
            'page'  => $shopApplies->currentPage(),
            'total' => $shopApplies->total(),
        ]);
    }

    /** 店铺详情 */
    public function show(Request $request, string $id)
    {
        $shopApply = ShopApply::with(['province:id,name', 'city:id,name', 'district:id,name', 'township:id,name'])
            ->find((int) $id);

        if (!$shopApply) {
            return ApiResponse::error('申请不存在');
        }

        if ((int) $shopApply->user_id !== (int) $request->user()->id) {
            return ApiResponse::error('您没有权限查看该店铺申请');
        }

        // 主体哈希只用于服务端去重, 不返回给客户端; 身份证号解密后仅供本人查看
        $shopApply->makeHidden(['subject_code', 'id_card_no_hash']);

        // 解密
        $shopApply->real_name = decrypt($shopApply->real_name);
        $shopApply->id_card_no = decrypt($shopApply->id_card_no);
        $shopApply->credit_code = $shopApply->credit_code ? decrypt($shopApply->credit_code) : null;

        return ApiResponse::success($shopApply);
    }

    /**
     * 用户开通店铺(审核通过后设置店铺账号密码), 生成 shop_admin 和 shop 数据
     */
    public function activate(Request $request)
    {
        $validated = $request->validate([
            'apply_id'         => 'required|integer|min:1',
            'username'         => 'required|string|max:50',
            'password'         => 'required|string|min:8|max:20',
        ]);

        $userId = (int) $request->user()->id;
        $startTime = microtime(true);
        $base = $this->applyLogBase('create', '开通店铺');
        $createdAdmin = null;
        $createdShop = null;

        try {
            $error = DB::transaction(function () use ($validated, $userId, &$createdAdmin, &$createdShop) {
                // 加锁查询, 避免并发重复开通
                $shopApply = ShopApply::where('id', $validated['apply_id'])
                    ->where('user_id', $userId)
                    ->lockForUpdate()
                    ->first();
                if (!$shopApply) {
                    return '申请不存在';
                }

                // 只有审核通过(1)的申请才能开通店铺
                if ((int) $shopApply->status !== 1) {
                    return '申请未通过审核，无法开通店铺';
                }

                // 一个申请只能开通一次
                if (ShopAdmin::where('apply_id', $shopApply->id)->exists()) {
                    return '该申请已开通店铺，请勿重复提交';
                }

                // 店铺账号全平台唯一
                if (ShopAdmin::where('username', $validated['username'])->exists()) {
                    return '该店铺账号已被使用';
                }
                // 手机号唯一
                if (ShopAdmin::where('contact_phone', $shopApply->contact_phone)->exists()) {
                    return '该手机号已被使用';
                }

                $shopAdmin = ShopAdmin::create([
                    'apply_id'      => $shopApply->id,
                    'subject_type'  => $shopApply->subject_type,
                    'subject_code'  => $shopApply->subject_code,
                    'contact_phone' => $shopApply->contact_phone,
                    'username'      => $validated['username'],
                    'password'      => bcrypt($validated['password']),
                ]);

                $shop = Shop::create([
                    'shop_admin_id' => $shopAdmin->id,
                    'subject_type'  => $shopApply->subject_type,
                    'shop_name'     => $shopApply->shop_name,
                    'province_id'   => $shopApply->province_id,
                    'city_id'       => $shopApply->city_id,
                    'district_id'   => $shopApply->district_id,
                    'township_id'   => $shopApply->township_id,
                    'address'       => $shopApply->address,
                    'contact_phone' => $shopApply->contact_phone,
                ]);

                $shopApply->update([
                    'shop_id' => $shop->id,
                ]);

                $createdAdmin = $shopAdmin;
                $createdShop = $shop;

                return null;
            });
        } catch (\Throwable $e) {
            // 异常必须抛出事务, 否则部分写入会被提交; 这里统一兜底并记录日志
            $this->recordOperationFail($base, $e, $startTime);
            report($e);

            return ApiResponse::error('店铺开通失败，请稍后重试');
        }

        if ($error !== null) {
            return ApiResponse::error($error);
        }

        // 开通成功日志：只记录店铺与账号基础信息，不记录密码、证件号等敏感字段
        $this->recordOperationLog(array_merge($base, [
            'target_id'   => $createdShop?->id,
            'target_name' => $createdShop?->shop_name ?? '',
            'new_values'  => [
                'apply_id'            => $createdAdmin?->apply_id,
                'shop_admin_id'       => $createdShop?->shop_admin_id,
                'shop_admin_username' => $createdAdmin?->username,
                'shop_name'           => $createdShop?->shop_name,
                'subject_type'        => (int) ($createdShop?->subject_type ?? 0),
                'province_id'         => (int) ($createdShop?->province_id ?? 0),
                'city_id'             => (int) ($createdShop?->city_id ?? 0),
                'district_id'         => (int) ($createdShop?->district_id ?? 0),
                'township_id'         => (int) ($createdShop?->township_id ?? 0),
                'address'             => $createdShop?->address,
                'contact_phone'       => $createdShop?->contact_phone,
            ],
            'duration_ms' => (int) round((microtime(true) - $startTime) * 1000),
        ]));

        return ApiResponse::success();
    }

    private function validateData(Request $request)
    {
        // 自然人主体必须符合零星小额标准
        $isNatural = (int) $request->input('subject_type') === 0;

        $data = $request->validate([
            'subject_type'     => 'required|integer|in:0,1,2',
            'real_name'        => 'required|string|max:50',
            'id_card_no'       => ['required', 'string', 'regex:/^\d{17}[\dXx]$/'],
            'id_card_front'    => 'required|string|max:255',
            'id_card_back'     => 'required|string|max:255',
            'credit_code'      => ['required_if:subject_type,1,2', 'nullable', 'regex:/^[0-9A-Z]{18}$/'],
            'business_license' => 'required_if:subject_type,1,2|nullable|string|max:255',
            'is_small_amount'  => $isNatural
                ? 'required|integer|in:1'
                : 'nullable|integer|in:0,1',
            'shop_name'        => 'required|string|max:128',
            'province_id'      => 'required|integer|min:1',
            'city_id'          => 'required|integer|min:1',
            'district_id'      => 'required|integer|min:1',
            'township_id'      => 'required|integer|min:0',
            'address'          => 'required|string|max:255',
            'contact_phone'    => ['required', 'size:11', 'regex:/^1[3-9]\d{9}$/', 'unique:shop_admin,contact_phone'],
        ], []);

        return $data;
    }

    /**
     * 创建或重新提交店铺申请
     *
     * @param  int|null  $shopApplyId  为 null 表示新建, 否则为驳回/撤销后再次提交的申请 ID
     * @return string|null  错误信息, null 表示成功
     */
    private function saveApply(Request $request, ?int $shopApplyId, ?ShopApply &$savedApply = null): ?string
    {
        $validated = $this->validateData($request);
        $userId = (int) $request->user()->id;

        // 当前身份
        $subjectType = (int) $validated['subject_type'];

        // 身份证号/统一社会信用代码规范化(末位 x 统一大写), 保证同一主体每次得到相同哈希
        $plainIdCardNo = strtoupper(trim($validated['id_card_no']));
        $plainCreditCode = $subjectType === 0 ? null : strtoupper(trim($validated['credit_code']));

        // 主体唯一编号: 用哈希做等值检索和去重
        // encrypt 使用随机 IV, 同一明文每次密文都不同, 无法用密文比对, 也不应解密全表比对
        // 自然人 = 身份证号哈希, 个体户/企业 = 统一社会信用代码哈希
        $subjectCode = hash('sha256', $subjectType === 0 ? $plainIdCardNo : $plainCreditCode);

        // 同一主体最多可申请店铺数: 自然人 1 家, 其他身份(个体户/企业) 3 家
        // 待审核/已通过视为已占用, 被驳回或撤销的可以重新申请
        $maxCount = $subjectType === 0 ? 1 : 3;

        // 按主体加互斥锁: shop_apply 对 subject_code 没有唯一约束,
        // 仅靠事务 + 行锁在"尚无记录"时无法阻止并发插入, 需用缓存锁把校验和写入串行化
        $lock = Cache::lock('shop-apply-subject:' . $subjectCode, 10);
        if (!$lock->get()) {
            return '操作过于频繁，请稍后再试';
        }

        try {
            return DB::transaction(function () use (
                $validated,
                $userId,
                $shopApplyId,
                $subjectType,
                $subjectCode,
                $maxCount,
                $plainIdCardNo,
                $plainCreditCode,
                &$savedApply
            ) {
                if ($shopApplyId !== null) {
                    // 编辑: 必须存在且属于当前用户
                    $apply = ShopApply::where('id', $shopApplyId)
                        ->where('user_id', $userId)
                        ->lockForUpdate()
                        ->first();
                    if (!$apply) {
                        return '申请不存在';
                    }
                    // 只允许驳回(2)/用户撤销(3)的申请重新提交, 已通过/待审核的不可修改
                    if (!in_array((int) $apply->status, [2, 3], true)) {
                        return '仅被驳回或已撤销的申请可修改后重新提交';
                    }
                } else {
                    $pending = ShopApply::where('user_id', $userId)
                        ->where('status', 0)
                        ->lockForUpdate()
                        ->first();
                    if ($pending) {
                        return '您已提交申请，无需重复提交';
                    }
                }

                $applyCount = ShopApply::where('subject_code', $subjectCode)
                    ->whereIn('status', [0, 1])
                    // 编辑时排除自身, 避免自身占用数影响上限判断
                    ->when($shopApplyId !== null, fn($query) => $query->where('id', '!=', $shopApplyId))
                    ->lockForUpdate()
                    ->get()
                    ->count();
                if ($applyCount >= $maxCount) {
                    return $subjectType === 0 ? '自然人只能申请一家店铺' : '该主体最多申请 3 家店铺';
                }

                // 加密存储(仅用于展示时 decrypt, 不参与比对)
                $data = [
                    'subject_type'     => $subjectType,
                    'real_name'        => encrypt($validated['real_name']),
                    'id_card_no'       => encrypt($plainIdCardNo),
                    'id_card_front'    => $validated['id_card_front'],
                    'id_card_back'     => $validated['id_card_back'],
                    'credit_code'      => $subjectType === 0 ? null : encrypt($plainCreditCode),
                    'business_license' => $subjectType === 0 ? null : ($validated['business_license'] ?? null),
                    'is_small_amount'  => (int) ($validated['is_small_amount'] ?? 0),
                    'shop_name'        => $validated['shop_name'],
                    'province_id'      => $validated['province_id'],
                    'city_id'          => $validated['city_id'],
                    'district_id'      => $validated['district_id'],
                    'township_id'      => $validated['township_id'],
                    'address'          => $validated['address'],
                    'contact_phone'    => $validated['contact_phone'],
                    'id_card_no_hash'  => $subjectType === 0 ? $subjectCode : null,
                    'subject_code'     => $subjectCode,
                ];

                if ($shopApplyId !== null) {
                    // 驳回后重新提交: 重置为待审核, 清空审核信息, 保留原申请单号
                    $data['status'] = 0;
                    $data['audit_remark'] = '';
                    $data['audited_at'] = null;
                    $data['auditor_id'] = null;
                    $apply->update($data);
                    $savedApply = $apply;
                } else {
                    // 单号: SH + 年月日 + 6位随机(共16位), 唯一性由唯一索引保证
                    $data['apply_no'] = 'SH' . now()->format('Ymd') . strtoupper(Str::random(6));
                    $data['user_id'] = $userId;
                    $savedApply = ShopApply::create($data);
                }

                return null;
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * 店铺申请日志基础字段
     */
    private function applyLogBase(string $action, string $description): array
    {
        return [
            'module'      => 'shop',
            'action'      => $action,
            'target_type' => 'shop_apply',
            'description' => $description,
        ];
    }

    /**
     * 店铺申请日志快照（不记录加密证件、身份证号、主体哈希等敏感字段）
     */
    private function applySnapshot(?ShopApply $apply): array
    {
        if (!$apply) {
            return [];
        }

        return [
            'apply_no'        => $apply->apply_no,
            'subject_type'    => (int) $apply->subject_type,
            'shop_name'       => $apply->shop_name,
            'contact_phone'   => $apply->contact_phone,
            'province_id'     => (int) $apply->province_id,
            'city_id'         => (int) $apply->city_id,
            'district_id'     => (int) $apply->district_id,
            'township_id'     => (int) $apply->township_id,
            'address'         => $apply->address,
            'is_small_amount' => (int) $apply->is_small_amount,
            'status'          => (int) $apply->status,
            'audit_remark'    => $apply->audit_remark ?? '',
        ];
    }
}
