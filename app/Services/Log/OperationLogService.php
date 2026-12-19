<?php

namespace App\Services\Log;

use App\Models\Log\OperationLog;
use App\Models\Shop\ShopAdmin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Throwable;

class OperationLogService
{
    protected function toArray(mixed $data): array
    {
        if ($data instanceof Model) {
            return $data->getAttributes();
        }

        return is_array($data) ? $data : [];
    }

    /**
     * 不允许记录的敏感字段
     */
    protected const EXCLUDED_FIELDS = [
        'password',
        'password_confirmation',
        'current_password',
        'new_password',
        'access_token',
        'refresh_token',
        'token',
        'authorization',
        'pay_password',
        'secret',
        'private_key',
        'id_card',
        'id_card_no',
        'id_card_no_hash',
        'credit_code',
        'subject_code',
        'bank_card',
        // 体积过大的业务字段不进入日志：详情 HTML、规格 JSON、购物车快照、SKU 规格明细
        'detail_html',
        'mobile_detail_html',
        'spec_json',
        'snapshot_json',
        'sku_specs',
        'sku_spec',
    ];

    /**
     * 需要脱敏的字段
     */
    protected const MASKED_FIELDS = [
        'mobile',
        'phone',
        'contact_phone',
        'email',
        'bank_account',
    ];

    /** 单字段字符串最大长度，超出部分截断，避免日志体积失控 */
    protected const MAX_STRING_LENGTH = 500;

    /** 创建操作日志 */
    public function record(array $data): OperationLog
    {
        $request = app()->bound('request') ? request() : null;

        $operator = $this->resolveOperator($request);

        // 允许调用方显式传入操作人信息，用于登录等尚未建立认证上下文、但能确定操作人的场景
        if (array_key_exists('operator_id', $data)
            || array_key_exists('operator_type', $data)
            || array_key_exists('operator_name', $data)
        ) {
            $operator = [
                'id'      => $data['operator_id'] ?? $operator['id'],
                'type'    => $data['operator_type'] ?? $operator['type'],
                'name'    => $data['operator_name'] ?? $operator['name'],
                'shop_id' => $data['shop_id'] ?? $operator['shop_id'],
            ];
        }

        $diff = $this->buildDiff(
            $data['old_values'] ?? [],
            $data['new_values'] ?? []
        );

        return OperationLog::create([
            // 操作人
            'operator_id'   => $operator['id'],
            'operator_type' => $operator['type'],
            'operator_name' => $operator['name'],

            // 店铺
            'shop_id' => $operator['shop_id'],

            // 操作模块
            'module' => $data['module'] ?? '',
            'action' => $data['action'] ?? '',

            // 操作对象
            'target_type' => $data['target_type'] ?? '',
            'target_id'   => $data['target_id'] ?? '',
            'target_name' => $data['target_name'] ?? '',

            // 操作描述
            'description' => $data['description'] ?? '',

            // 修改前后数据
            'old_values' => $diff['old_values'],
            'new_values' => $diff['new_values'],

            // 请求信息
            'ip'         => $request?->ip() ?? '',
            'user_agent' => $request ?
                Str::limit($request->userAgent() ?? '', 500, '')
                :  null,
            'request_method' => $request?->method() ?? '',
            'request_url'    => $request?->path() ?? '',
            'trace_id'       => $request?->attributes->get('trace_id') ?? '',

            // 执行结果
            'status'      => $data['status'] ?? 1,
            'error_msg'   => $data['error_msg'] ?? '',
            'duration_ms' => $data['duration_ms'] ?? 0,

            'created_at' => now(),
        ]);
    }

    /**
     * 记录失败操作日志
     * 约定在业务异常发生、事务回滚之后调用（事务外写入才能保留失败日志）；
     * 日志写入本身失败时忽略，避免掩盖原始业务异常。
     *
     * @param  array  $base       日志基础字段（module/action/target_type/target_id/target_name/description）
     * @param  Throwable  $e      捕获到的业务异常，用于提取 error_msg
     * @param  float  $startTime  操作开始时间（microtime(true)），用于计算 duration_ms
     */
    public function recordFail(array $base, Throwable $e, float $startTime): void
    {
        try {
            $this->record(array_merge($base, [
                // 执行结果：0=失败
                'status'      => 0,
                // error_msg 字段长度 255，超长截断
                'error_msg'   => Str::limit($e->getMessage(), 255, ''),
                'duration_ms' => (int) round((microtime(true) - $startTime) * 1000),
            ]));
        } catch (Throwable) {
            // 忽略日志写入异常，保证原始异常继续向上抛出
        }
    }

    /** 获取当前操作人 */
    protected function resolveOperator(?Request $request): array
    {
        if (!$request) {
            return [
                'id'      => null,
                'type'    => 'task',
                'name'    => '系统任务',
                'shop_id' => null
            ];
        }

        // 按项目实际 guard 顺序识别
        $guards = [
            'shop'    => 'shop',
            'app'     => 'app',
            // 'web'     => 'system',
            'sanctum' => 'system',
        ];

        foreach ($guards as $guard => $type) {
            $user = Auth::guard($guard)->user();

            if (!$user) {
                continue;
            }

            // 商家账号归属的店铺：主账号取自身店铺，子账号取主账号的店铺
            $shopId = null;
            if ($type === 'shop' && $user instanceof ShopAdmin) {
                $shopId = $user->resolveShop()?->id;
            }

            return [
                'id'      => $user->getAuthIdentifier(),
                'type'    => $type,
                'name'    => $user->name ?? $user->username ?? '',
                'shop_id' => $shopId,
            ];
        }

        return [
            'id'      => null,
            'type'    => 'system',
            'name'    => '未知操作人',
            'shop_id' => null
        ];
    }

    /** 敏感字段过滤及脱敏 */
    protected function sanitize(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            $field = strtolower((string) $key);

            // 完全排除敏感字段
            if (in_array($field, self::EXCLUDED_FIELDS)) {
                continue;
            }

            // 递归处理嵌套数组
            if (is_array($value)) {
                $value = $this->sanitize($value);
            }

            // 脱敏处理
            if (
                in_array($field, self::MASKED_FIELDS, true)
                && is_string($value)
            ) {
                $value = $this->maskValue($field, $value);
            } elseif (is_string($value) && mb_strlen($value) > self::MAX_STRING_LENGTH) {
                // 超长字符串统一截断，避免大段文案/HTML 写入日志
                $value = Str::limit($value, self::MAX_STRING_LENGTH, '...(已截断)');
            }

            $result[$key] = $value;
        }

        return $result;
    }

    /** 脱敏处理 */
    protected function maskValue(string $field, string $value): string
    {
        if ($field === 'mobile' || $field === 'phone' || $field === 'contact_phone') {
            return strlen($value) >= 7
                ? substr($value, 0, 3) . '****' . substr($value, -4)
                : '****';
        }

        if ($field === 'email') {
            $parts = explode('@', $value, 2);

            if (count($parts) !== 2) {
                return '****';
            }

            return substr($parts[0], 0, 1)
                . '***@'
                . $parts[1];
        }

        if ($field === 'bank_account') {
            return strlen($value) >= 4
                ? '****' . substr($value, -4)
                : '****';
        }

        return '****';
    }

    /** 生成新旧数据差异 */
    protected function buildDiff(
        array $oldData,
        array $newData,
    ): array {
        $oldValues = [];
        $newValues = [];

        foreach ($newData as $key => $newValue) {
            // 不记录主键, 时间戳等无意义字段
            if (in_array($key, [
                'id',
                'created_at',
                'updated_at',
                'deleted_at',
                'created_at_ts',
                'updated_at_ts',
            ], true)) {
                continue;
            }

            $oldValue = $oldData[$key] ?? null;

            // 严格比较, 避免类型变化被忽略
            if ($this->normalizeValue($oldValue) === $this->normalizeValue($newValue)) {
                continue;
            }

            $oldValues[$key] = $oldValue;
            $newValues[$key] = $newValue;
        }

        // 处理新数据中已经不存在的字段
        foreach ($oldData as $key => $oldValue) {
            if (array_key_exists($key, $newData)) {
                continue;
            }

            if (in_array($key, [
                'id',
                'created_at',
                'updated_at',
                'deleted_at',
                'created_at_ts',
                'updated_at_ts',
            ], true)) {
                continue;
            }

            $oldValues[$key] = $oldValue;
            $newValues[$key] = null;
        }

        return [
            'old_values' => $this->sanitize($oldValues),
            'new_values' => $this->sanitize($newValues),
        ];
    }

    /** 统一比较值 */
    protected function normalizeValue(mixed $value): string
    {
        return json_encode(
            $value,
            JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
                | JSON_PRESERVE_ZERO_FRACTION
        ) ?: '';
    }
}
