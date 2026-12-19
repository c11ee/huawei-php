<?php

namespace App\Traits;

use App\Services\Log\OperationLogService;
use Illuminate\Support\Facades\DB;
use Throwable;

trait RecordsOperationLog
{
    /**
     * 在事务中执行写操作并记录操作日志
     * 
     * @param array $base 成功/失败日志共用的基础字段(module/action/target_type/target_name/description)
     * @param callable $callback 业务闭包, 返回日志数组, 每个元素一条日志 (target_id/old_values/new_values/target_name)
     */
    protected function transactionWithLog(array $base, callable $callback): mixed
    {
        $startTime = microtime(true);
        $logService = app(OperationLogService::class);

        try {
            return DB::transaction(function () use ($base, $callback, $logService, $startTime) {
                $logs = $callback();

                foreach ($logs as $fields) {
                    $logService->record(array_merge($base, $fields, [
                        'duration_ms' => (int) round((microtime(true) - $startTime) * 1000),
                    ]));
                }

                return $logs;
            });
        } catch (Throwable $e) {
            // 事务已回滚, 事务外补写失败日志, 再把原始异常抛出交给全局异常处理
            $logService->recordFail($base, $e, $startTime);
            throw $e;
        }
    }

    /**
     * 记录单条操作日志（适用于登录、退出、流程较复杂且自行管理事务的场景）
     */
    protected function recordOperationLog(array $data): void
    {
        app(OperationLogService::class)->record($data);
    }

    /**
     * 记录失败操作日志（供自行管理事务的控制器在 catch 中调用）
     */
    protected function recordOperationFail(array $base, Throwable $e, float $startTime): void
    {
        app(OperationLogService::class)->recordFail($base, $e, $startTime);
    }
}
