<?php

/**
 * DouPHP®
 * ------------------------------------------------------------------------------------
 * 版权所有 2013-2026 漳州豆壳网络科技有限公司，并保留所有权利。
 * 网站地址: http://www.douphp.com
 * ------------------------------------------------------------------------------------
 * 这不是一个自由软件！您只能在遵守授权协议前提下对程序代码进行修改和使用；不允许对程序代码以任何形式任何目的的再发布。
 * 授权协议: http://www.douphp.com/license.html
 * ------------------------------------------------------------------------------------
 * Author: DouCo® Co.,Ltd.
 * Release Date: 2026-12-12
 */

namespace Dou\Core\Service\Order;

use Dou\Core\Domain\Order\OrderStatus;
use Dou\Core\Facade\DB;
use Dou\Core\Foundation\Configuration\Config;
use Dou\Core\Foundation\Container\Container;
use Dou\Core\Foundation\Extension\Module;
use Dou\Core\Infra\Log\Log;
use Dou\Core\Service\Aftersale\AftersaleAutoFlow;
use Dou\Core\Service\BaseService;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 订单后台/定时任务相关动作（自动评价、自动售后失效、自动取消未付款订单）。
 *
 * 与日常请求解耦的批量动作，通常由后台 cron 或前台请求顺带触发；本类内方法均自带事务与回滚。
 */
class OrderScheduledTasks extends BaseService
{
    /** @var array 错误日志 */
    private $error_log = array();

    /** @var OrderReconciliation */
    private $reconciliation;

    /** @var OrderCancellation */
    private $cancellation;

    /**
     * @param OrderReconciliation $reconciliation 支付对账服务
     * @param OrderCancellation $cancellation 统一取消服务
     */
    public function __construct(OrderReconciliation $reconciliation, OrderCancellation $cancellation)
    {
        $this->reconciliation = $reconciliation;
        $this->cancellation = $cancellation;
    }

    /**
     * 主动对账：包装 {@see OrderReconciliation::reconcilePendingPayments()}，
     * 给 cron 调度入口和 lottery 兜底入口共用。
     *
     * @param array $options 透传给 OrderReconciliation
     * @return array stats
     */
    public function reconcilePendingPayments(array $options = array())
    {
        if (!DB::tableExist('order_payment')) {
            return array();
        }
        try {
            return $this->reconciliation->reconcilePendingPayments($options);
        } catch (\Exception $e) {
            $this->logError('reconcile_pending_payments error: ' . $e->getMessage());
            return array();
        }
    }

    /**
     * 关闭超期 pending payment：包装 {@see OrderReconciliation::expirePastDuePayments()}。
     *
     * @param array $options
     * @return int closed count
     */
    public function expirePastDuePayments(array $options = array())
    {
        if (!DB::tableExist('order_payment')) {
            return 0;
        }
        try {
            return $this->reconciliation->expirePastDuePayments($options);
        } catch (\Exception $e) {
            $this->logError('expire_past_due_payments error: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * 超过评价时限的订单自动评价（含批量自动好评）。
     *
     * @param array $where_conditions 附加过滤条件（field => value）
     * @return bool 是否有更新发生
     */
    public function autoUpdateComment($where_conditions = array())
    {
        if (!Config::get('features.comment', false)) {
            return false;
        }

        try {
            $timeout = (Config::has('param.order_allow_comment_time')
                ? intval(Config::get('param.order_allow_comment_time'))
                : 168) * 3600;
            $time_limit = date('Y-m-d H:i:s', time() - $timeout);

            $query_obj = DB::table('order')
                ->where('status', OrderStatus::COMPLETED)
                ->where('allow_comment', '1')
                ->whereIn('module', array('product', 'item', 'equipment', 'course', 'download'))
                ->where('shipped_at', 'IS NOT NULL')
                ->where('shipped_at', '<', $time_limit)
                ->where(function ($q) use ($time_limit) {
                    $q->where('pay_id', '<>', 'cod')->whereOr('paid_at', '<', $time_limit);
                })
                ->limit(200);

            if (is_array($where_conditions) && !empty($where_conditions)) {
                foreach ($where_conditions as $field => $value) {
                    if ((string) $field === 'order_id') {
                        $field = 'id';
                    }
                    $query_obj->where($field, $value);
                }
            }

            $query = $query_obj->select();
            $updated = false;

            DB::beginTransaction();

            foreach ((array) $query as $row) {
                $orderId = isset($row['id']) ? (int) $row['id'] : 0;
                if ($orderId <= 0) {
                    continue;
                }

                // 先生成默认好评，再标记条目已评论；顺序反了会永远查不到 comment=0 的条目
                $this->autoGoodComment($orderId);

                DB::table('order')
                    ->where('id', $orderId)
                    ->data(array('allow_comment' => '0'))
                    ->update();

                DB::table('order_item')
                    ->where('order_id', $orderId)
                    ->data(array('comment' => '1'))
                    ->update();

                $updated = true;
            }

            DB::commit();
            return $updated;
        } catch (\Exception $e) {
            try {
                DB::rollback();
            } catch (\Exception $rollback_e) {
                $this->logError('Rollback failed in auto_update_comment: ' . $rollback_e->getMessage());
            }

            $this->logError('auto_update_comment error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * 超过售后时限的订单自动取消「可申请售后」标记。
     *
     * @param array $where_conditions 附加过滤条件
     * @return bool
     */
    public function autoUpdateAftersaleStatus($where_conditions = array())
    {
        if (!Config::get('features.aftersale', false)) {
            return false;
        }

        try {
            $timeout = (Config::has('param.order_allow_aftersale_time')
                ? intval(Config::get('param.order_allow_aftersale_time'))
                : 168) * 3600;
            $time_limit = date('Y-m-d H:i:s', time() - $timeout);

            $query_obj = DB::table('order')
                ->where('status', 'IN', array(OrderStatus::COMPLETED, OrderStatus::PARTIAL_REFUNDED))
                ->where('allow_aftersale', '1')
                ->where('shipped_at', 'IS NOT NULL')
                ->where('shipped_at', '<', $time_limit)
                ->where(function ($q) use ($time_limit) {
                    $q->where('pay_id', '<>', 'cod')->whereOr('paid_at', '<', $time_limit);
                })
                ->limit(200);

            if (is_array($where_conditions) && !empty($where_conditions)) {
                foreach ($where_conditions as $field => $value) {
                    if ((string) $field === 'order_id') {
                        $field = 'id';
                    }
                    $query_obj->where($field, $value);
                }
            }

            return $query_obj->data(array('allow_aftersale' => '0'))->update() !== false;
        } catch (\Exception $e) {
            $this->logError('auto_update_aftersale_status error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * 自动取消未付款超时订单（同步释放库存、优惠券、钱包腿与 pending 支付）。
     *
     * @param array $where_conditions 附加过滤条件
     * @param int|null $cancelCount 本轮取消数量
     * @return bool
     */
    public function autoCancelOrder($where_conditions = array(), &$cancelCount = null)
    {
        $cancelCount = 0;
        try {
            // 与收银台、支付单过期时间共用同一口径：配置 <= 0 时按默认 60 分钟
            $timeoutMinutes = OrderCheckoutOptions::payTimeoutMinutes();
            $timeout = $timeoutMinutes * 60;
            $time_limit = date('Y-m-d H:i:s', time() - $timeout);

            $orderTable = DB::tableName('order');
            $paymentTable = DB::tableName('order_payment');
            $query_obj = DB::table('order')
                ->where('status', OrderStatus::PENDING)
                ->where('created_at', '<', $time_limit)
                ->whereRaw('NOT EXISTS (SELECT 1 FROM ' . $paymentTable . ' p WHERE p.order_id = ' . $orderTable . '.id'
                    . " AND p.status = 'pending' AND p.gateway NOT IN ('wallet', 'cod', 'offlinepay'))")
                ->order('id ASC')
                ->limit(200);

            if (is_array($where_conditions) && !empty($where_conditions)) {
                foreach ($where_conditions as $field => $value) {
                    if ((string) $field === 'order_id') {
                        $field = 'id';
                    }
                    $query_obj->where($field, $value);
                }
            }

            $query = $query_obj->select();
            $cancelled = false;

            foreach ((array) $query as $row) {
                $orderSn = isset($row['order_sn']) ? (string) $row['order_sn'] : '';
                if ($orderSn === '') {
                    continue;
                }
                if ($this->cancellation->cancel($orderSn, 'auto cancelled (timeout)', 'system', 0, '', array(OrderStatus::PENDING))) {
                    $cancelled = true;
                    $cancelCount++;
                }
            }

            return $cancelled;
        } catch (\Exception $e) {
            $this->logError('auto_cancel_order error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * 节流执行自动任务：同一进程只跑一次，跨进程 60 秒内最多跑一次。
     *
     * @return bool 是否实际执行
     */
    public function runIfDue()
    {
        static $ran = false;
        if ($ran) {
            return false;
        }
        $ran = true;

        if (PHP_SAPI === 'cli' || $this->hasRecentSchedule()) {
            return false;
        }
        $self = $this;
        register_shutdown_function(function () use ($self) {
            $self->runBatch('traffic');
        });
        return true;
    }

    /**
     * 判断固定调度最近是否正常执行。
     *
     * @return bool
     */
    public function hasRecentSchedule()
    {
        $marker = $this->stateDir() . 'order_cron.last';
        clearstatcache(true, $marker);
        return is_file($marker) && time() - (int) @filemtime($marker) < 300;
    }

    /**
     * 在站点任务锁内执行收款对账及订单和售后超时处理。
     *
     * @param string $source cron/manual/traffic
     * @param int $limit 本轮查单上限
     * @return array 本轮结果
     */
    public function runBatch($source, $limit = 50)
    {
        $runId = uniqid('order-');
        $dir = $this->stateDir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        $lockFile = $dir . 'order_tasks.lock';
        $fp = @fopen($lockFile, 'c+b');
        if ($fp === false) {
            Log::orderEvent('order_tasks_lock_failed', array('source' => $source, 'run_id' => $runId), Log::ERROR);
            return array('status' => 'failed');
        }
        try {
            if (!@flock($fp, LOCK_EX | LOCK_NB)) {
                return array('status' => 'busy');
            }

            $state = fstat($fp);
            if ($source === 'traffic' && ($this->hasRecentSchedule()
                || ($state['size'] > 0 && time() - (int) $state['mtime'] < 60))) {
                return array('status' => 'skipped');
            }
            rewind($fp);
            $savedState = json_decode((string) stream_get_contents($fp), true);
            $cursor = is_array($savedState) && isset($savedState['cursor']) ? (int) $savedState['cursor'] : 0;
            $expiryCursor = is_array($savedState) && isset($savedState['expiry_cursor']) ? (int) $savedState['expiry_cursor'] : 0;
            $captureCursor = is_array($savedState) && isset($savedState['capture_cursor']) ? (int) $savedState['capture_cursor'] : 0;
            $entitlementCursor = is_array($savedState) && isset($savedState['entitlement_cursor']) ? (int) $savedState['entitlement_cursor'] : 0;
            $start = microtime(true);
            $errorCount = count($this->error_log);
            $limit = max(1, (int) $limit);
            $stats = DB::tableExist('order_payment')
                ? $this->reconciliation->reconcilePendingPayments(array('limit' => $limit, 'cursor' => $cursor,
                    'capture_cursor' => $captureCursor, 'source' => $source, 'run_id' => $runId))
                : array();
            $stats['expired'] = DB::tableExist('order_payment')
                ? $this->reconciliation->expirePastDuePayments(array('limit' => $limit, 'cursor' => $expiryCursor,
                    'source' => $source, 'run_id' => $runId), $expiryCursor)
                : 0;
            $stats['entitlements_retried'] = $this->retryEntitlements($limit, $entitlementCursor);
            $stats['cancelled'] = 0;
            $stats['aftersales'] = 0;
            if ($source !== 'manual') {
                $this->autoCancelOrder(array(), $stats['cancelled']);
                $this->autoUpdateAftersaleStatus();
                $this->autoUpdateComment();
                if (Config::get('features.aftersale', false) && Module::has('aftersale') && class_exists(AftersaleAutoFlow::class)) {
                    $stats['aftersales'] = Container::getInstance()->make(AftersaleAutoFlow::class)->run($limit);
                }
            }
            $taskFailures = count($this->error_log) - $errorCount;
            if ($source === 'cron' && $taskFailures === 0 && !@touch($dir . 'order_cron.last')) {
                throw new \RuntimeException('order schedule marker could not be written');
            }
            rewind($fp);
            ftruncate($fp, 0);
            fwrite($fp, json_encode(array('cursor' => isset($stats['cursor']) ? (int) $stats['cursor'] : 0,
                'expiry_cursor' => (int) $expiryCursor,
                'capture_cursor' => isset($stats['capture_cursor']) ? (int) $stats['capture_cursor'] : 0,
                'entitlement_cursor' => $entitlementCursor)));
            fflush($fp);
            $stats['status'] = $taskFailures === 0 ? 'completed' : 'failed';
            $stats['failed'] = (isset($stats['failed']) ? (int) $stats['failed'] : 0) + $taskFailures;
            $stats['source'] = $source;
            $stats['run_id'] = $runId;
            $stats['duration_ms'] = (int) round((microtime(true) - $start) * 1000);
            Log::orderEvent($taskFailures === 0 ? 'order_tasks_completed' : 'order_tasks_failed',
                $stats, $taskFailures === 0 ? Log::INFO : Log::ERROR);
            return $stats;
        } catch (\Exception $e) {
            Log::orderEvent('order_tasks_failed', array('source' => $source, 'run_id' => $runId), Log::ERROR);
            return array('status' => 'failed');
        } catch (\Throwable $e) {
            Log::orderEvent('order_tasks_failed', array('source' => $source, 'run_id' => $runId), Log::ERROR);
            return array('status' => 'failed');
        } finally {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
    }

    /**
     * 按订单编号轮转补发已经收款的套餐权益。
     *
     * @param int $limit 每批订单数
     * @param int $cursor 批次游标
     * @return int 已补发订单数
     */
    private function retryEntitlements($limit, &$cursor)
    {
        $order = DB::tableName('order');
        $item = DB::tableName('order_item');
        $filters = array();
        if (Config::get('features.vip', false)) {
            $vip = DB::tableName('vip');
            $filters[] = "(o.module IN ('vip_package','vip') AND EXISTS (SELECT 1 FROM $item i WHERE i.order_id=o.id AND i.snapshot IS NOT NULL)"
                . " AND NOT EXISTS (SELECT 1 FROM $vip v WHERE v.order_sn=o.order_sn AND v.user_id=o.user_id))";
        }
        if (Config::get('features.geo', false)) {
            $geo = DB::tableName('geo_subscription');
            $filters[] = "(o.module='geo_package' AND NOT EXISTS (SELECT 1 FROM $geo g WHERE g.order_sn=o.order_sn))";
        }
        if (!$filters) {
            return 0;
        }
        $query = DB::query("SELECT o.id, o.module FROM $order o WHERE o.id>" . (int) $cursor
            . " AND o.status IN ('paid','completed','partial_refunded') AND (" . implode(' OR ', $filters)
            . ') ORDER BY o.id ASC LIMIT ' . (int) $limit);
        $count = 0;
        $scanned = 0;
        while ($row = DB::fetchAssoc($query)) {
            $scanned++;
            $cursor = (int) $row['id'];
            try {
                if ($row['module'] === 'geo_package') {
                    $orderItem = DB::table('order_item')->where('order_id', $cursor)->where('module', 'geo_package')->find();
                    $ok = $orderItem && (new \Dou\Core\Service\Geo\GeoService())->handle(
                        \Dou\Core\Foundation\Event\Scene\SceneNames::ORDER_PAID, array('order_item' => $orderItem));
                } else {
                    $ok = (new \Dou\Core\Service\Vip\VipService())->fulfill($cursor);
                }
                if ($ok) {
                    $count++;
                } else {
                    $this->logError('order entitlement retry failed', array('order_id' => $cursor));
                }
            } catch (\Exception $e) {
                $this->logError('order entitlement retry failed: ' . $e->getMessage(), array('order_id' => $cursor));
            }
        }
        if ($scanned < $limit) {
            $cursor = 0;
        }

        return $count;
    }

    /**
     * 获取任务锁和调度标记的目录。
     *
     * @return string
     */
    private function stateDir()
    {
        return defined('STORAGE_PATH') ? STORAGE_PATH . 'state/' : sys_get_temp_dir() . DIRECTORY_SEPARATOR;
    }

    /**
     * 为指定订单的未评论项写入默认 5 星好评。
     *
     * 系统自动生成的匿名评价，不记录人工 IP；ip 字段留空，与 anonymous=1 语义保持一致。
     *
     * @param int $order_id
     * @return void
     */
    private function autoGoodComment($order_id)
    {
        try {
            $created_at = date('Y-m-d H:i:s');
            $content = lang('comment_content_default');

            $query_item = DB::table('order_item')
                ->where('order_id', $order_id)
                ->where('comment', '0')
                ->select();

            foreach ($query_item as $row) {
                $exists = DB::table('comment')
                    ->where('order_item_id', $row['id'])
                    ->exists();

                if (!$exists) {
                    DB::table('comment')->data(array(
                        'user_id' => $row['user_id'],
                        'order_item_id' => $row['id'],
                        'module' => $row['module'],
                        'item_id' => $row['item_id'],
                        'content' => $content,
                        'star' => '5',
                        'anonymous' => '1',
                        'ip' => '',
                        'created_at' => $created_at,
                    ))->insert();
                }
            }
        } catch (\Exception $e) {
            $this->logError('auto_good_comment error: ' . $e->getMessage(), array('order_id' => $order_id));
        }
    }

    /**
     * 记录错误：写入实例日志数组，同时投递到 Log::error（channel=order）。
     *
     * @param string $message
     * @param array $data
     * @return void
     */
    private function logError($message, $data = array())
    {
        $this->error_log[] = array(
            'time' => time(),
            'message' => $message,
            'data' => $data,
        );

        Log::error($message, array(
            'channel' => 'order',
            'module' => 'order',
            'payload' => is_array($data) ? $data : array(),
        ));
    }
}
