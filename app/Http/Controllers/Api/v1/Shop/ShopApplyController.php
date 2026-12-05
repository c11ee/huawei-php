<?php

namespace App\Http\Controllers\Api\v1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Shop\Shop;
use App\Models\Shop\ShopAdmin;
use App\Models\Shop\ShopApply;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ShopApplyController extends Controller
{
    /** 提交申请 */
    public function store(Request $request)
    {
        $validated = $this->validateData($request);
        $userId = $request->user()->id;

        // 当前身份
        $subject_type = (int) $validated['subject_type'];

        // 身份证号规范化(末位 x 统一大写), 保证同一证件每次得到相同哈希
        $plain_id_card_no = strtoupper(trim($validated['id_card_no']));

        // 主体唯一编号: 用哈希做等值检索和去重
        // encrypt 使用随机 IV, 同一明文每次密文都不同, 无法用密文比对, 也不应解密全表比对
        // 自然人 = 身份证号哈希, 个体户/企业 = 统一社会信用代码哈希
        $subject_code = $subject_type === 0
            ? hash('sha256', $plain_id_card_no)
            : hash('sha256', strtoupper(trim($validated['credit_code'])));

        // 同一主体最多可申请店铺数: 自然人 1 家, 其他身份(个体户/企业) 3 家
        // 待审核/已通过视为已占用, 被驳回或撤销的可以重新申请
        $max_count = $subject_type === 0 ? 1 : 3;

        // 校验和写入放在同一事务里加锁, 避免并发提交同时通过校验而超出上限
        $error = DB::transaction(function () use ($validated, $userId, $subject_type, $subject_code, $max_count, $plain_id_card_no) {
            $pending = ShopApply::where('user_id', $userId)
                ->where('status', 0)
                ->lockForUpdate()
                ->first();
            if ($pending) {
                return '您已提交申请，无需重复提交';
            }

            $apply_count = ShopApply::where('subject_type', $subject_type === 0 ? 0 : [1, 2])
                ->where('subject_code', $subject_code)
                ->whereIn('status', [0, 1])
                ->lockForUpdate()
                ->get()
                ->count();
            if ($apply_count >= $max_count) {
                return $subject_type === 0 ? '自然人只能申请一家店铺' : '该主体最多申请 3 家店铺';
            }

            // 加密存储(仅用于展示时 decrypt, 不参与比对)
            ShopApply::create(array_merge(
                $validated,
                [
                    'real_name'       => encrypt($validated['real_name']),
                    'id_card_no'      => encrypt($plain_id_card_no),
                    'id_card_no_hash' => $subject_type === 0 ? $subject_code : null,
                    'credit_code'     => $subject_type === 0 ? null : encrypt($validated['credit_code']),
                    'subject_code'    => $subject_code,
                    // 单号: SH + 年月日 + 6位随机(共16位), 唯一性由唯一索引保证
                    'apply_no'        => 'SH' . now()->format('Ymd') . strtoupper(Str::random(6)),
                    'user_id'         => $userId,
                ]
            ));

            return null;
        });

        if ($error !== null) {
            return ApiResponse::error($error);
        }

        return ApiResponse::success();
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

        if ($shopApply->user_id !== $request->user()->id) {
            return ApiResponse::error('您没有权限撤销该店铺申请');
        }

        $shopApply->update(['status' => 3]);

        return ApiResponse::success();
    }

    /** 编辑申请 (驳回用户再次提交申请, 还是同个申请) */
    public function update(Request $request)
    {
        $validated = $this->validateData($request);
        $shopApply = ShopApply::where('id', $request->input('id'))
            ->where('user_id', $request->user()->id)
            ->first();

        if (!$shopApply) {
            return ApiResponse::error('申请不存在');
        }

        $shopApply->update(array_merge(
            $validated,
            [
                'status' => 0,
            ]
        ));

        $shopApply->save();

        return ApiResponse::success($shopApply);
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

        // 遍历每一条，隐藏 append 的 city 字段
        $shopApplies->through(fn($item) => $item->makeHidden([
            'city',
            'city_name',
            'district',
            'district_name',
            'province',
            'province_name',
            'township_name'
        ]));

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

        $shopApply->makeHidden(['subject_code']);

        if ($shopApply->user_id !== $request->user()->id) {
            return ApiResponse::error('您没有权限查看该店铺申请');
        }

        // 解密
        $shopApply->real_name = decrypt($shopApply->real_name);
        $shopApply->id_card_no = decrypt($shopApply->id_card_no);
        $shopApply->credit_code = $shopApply->credit_code ? decrypt($shopApply->credit_code) : null;

        return ApiResponse::success($shopApply);
    }

    public function validateData(Request $request)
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
            'contact_phone'    => ['required', 'size:11', 'regex:/^1[3-9]\d{9}$/'],
        ], []);

        return $data;
    }
}
