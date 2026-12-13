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

use Dou\Core\Domain\Payment\PaymentStatus;
use Dou\Core\Facade\DB;
use Dou\Core\Foundation\Extension\Module;
use Dou\Core\Infra\Log\Log;
use Dou\Core\Infra\Plugin\Dto\PaymentQueryRequest;
use Dou\Core\Infra\Plugin\Dto\PaymentQueryResult;
use Dou\Core\Service\BaseService;
use Dou\Core\Service\Payment\PaymentService;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 支付对账服务。
 *
 * 触发场景：
 * - cron 周期任务：用户在主机面板/服务器挂 cron，按分钟级定期触发
 * - 前台 lottery 兜底：装不了 cron 的虚拟主机用户走低概率随机触发（带 flock 防并发）
 *
 * 工作原理：
 * - {@see reconcilePendingPayments()} 补做已入账的订单，并轮转查询近期可查支付流水。
 * - {@see expirePastDuePayments()} 查询到期线上支付后关闭，保留待审核凭证与已选货到付款。
 *
 * 只处理 provider 实现了 query 能力的支付方式（plugin 包安装后由聚合器调度）；
 * offlinepay / cod 及其它未实现 query 的插件统一跳过。
 *
 * plugin 模块为可选安装：支付注册表经 {@see Module::make('plugin.registry_aggregator')} 按需解析，
 * 未安装时 {@see reconcilePendingPayments()} 直接返回空 stats，不阻断订单服务构造。
 */
class OrderReconciliation extends BaseService
{
    /** 默认每批最多处理多少条 pending payment（避免被慢网关拖死一次请求）。 */
    const DEFAULT_BATCH_LIMIT = 50;

    /** 默认等待窗口下限：太短会和正常用户支付时序撞车。 */
    const DEFAULT_MIN_AGE_SECONDS = 300;

    /** 默认等待窗口上限：太长的 pending 一律由 expirePastDuePayments 兜底。 */
    const DEFAULT_MAX_AGE_SECONDS = 86400;

    /** @var PaymentService */
    private $paymentService;

    /**
     * @param PaymentService $paymentService
     */
    public function __construct(PaymentService $paymentService)
    {
        $this->paymentService = $paymentService;
    }

    /**
     * 补做已收款订单的状态收尾，再轮转查询待支付及近期关闭的可查询流水。
     *
     * @param array $options 批次数量、付款等待窗口、游标与来源
     * @return array 对账处理统计
     */
    public function reconcilePendingPayments(array $options = array())
    {
        $limit = isset($options['limit']) && (int) $options['limit'] > 0 ? (int) $options['limit'] : self::DEFAULT_BATCH_LIMIT;
        $cursor = isset($options['cursor']) ? max(0, (int) $options['cursor']) : 0;
        $captureCursor = isset($options['capture_cursor']) ? max(0, (int) $options['capture_cursor']) : 0;
        $source = isset($options['source']) ? (string) $options['source'] : 'system';
        $stats = array(
            'scanned' => 0,
            'succeeded' => 0,
            'closed' => 0,
            'failed' => 0,
            'pending' => 0,
            'skipped' => 0,
            'finalized' => $this->finalizeCapturedOrders($limit, $source, $captureCursor),
            'cursor' => 0,
        );
        $stats['capture_cursor'] = $captureCursor;

        $providers = $this->queryProviders();
        if (!$providers) {
            return $stats;
        }
        $now = time();
        $minAge = isset($options['min_age']) ? (int) $options['min_age'] : self::DEFAULT_MIN_AGE_SECONDS;
        $maxAge = isset($options['max_age']) ? (int) $options['max_age'] : self::DEFAULT_MAX_AGE_SECONDS;
        $candidates = (array) DB::table('order_payment')
            ->whereIn('gateway', array_keys($providers))
            ->whereIn('status', array(PaymentStatus::PENDING, PaymentStatus::CLOSED, PaymentStatus::FAILED))
            ->where('created_at', '<=', date('Y-m-d H:i:s', $now - $minAge))
            ->where('created_at', '>=', date('Y-m-d H:i:s', $now - $maxAge))
            ->where('id', '>', $cursor)->order('id ASC')->limit($limit)->select();

        foreach ($candidates as $payment) {
            $stats['scanned']++;
            $stats['cursor'] = (int) $payment['id'];
            $result = $this->queryPayment($payment, $providers[(string) $payment['gateway']], $source, 'reconciliation');
            $bucket = $result ? $this->applyQueryResult($payment, $result) : 'skipped';
            $stats[$bucket]++;
        }
        if ($stats['scanned'] < $limit) {
            $stats['cursor'] = 0;
        }

        return $stats;
    }

    /**
     * 查询已到期的线上支付后关闭；待人工核对的线下凭证与已选货到付款不在此关闭。
     *
     * @param array $options 批次数量、游标与来源
     * @param int|null $nextCursor 下一批起始游标
     * @return int 实际关闭的支付笔数
     */
    public function expirePastDuePayments(array $options = array(), &$nextCursor = null)
    {
        $limit = isset($options['limit']) && (int) $options['limit'] > 0 ? (int) $options['limit'] : self::DEFAULT_BATCH_LIMIT;
        $cursor = isset($options['cursor']) ? max(0, (int) $options['cursor']) : 0;
        $source = isset($options['source']) ? (string) $options['source'] : 'system';
        $orders = DB::tableName('order');
        $payments = DB::tableName('order_payment');
        $now = time();
        $expiredAt = date('Y-m-d H:i:s', $now);
        $createdAt = date('Y-m-d H:i:s', $now - OrderCheckoutOptions::payTimeoutMinutes() * 60);
        $query = DB::query("SELECT p.* FROM {$payments} p INNER JOIN {$orders} o ON o.id = p.order_id"
            . " WHERE p.status = 'pending' AND p.id > " . $cursor
            . " AND (p.expired_at <= '" . $expiredAt . "' OR (o.status = 'pending' AND o.created_at <= '" . $createdAt . "'))"
            . " AND (p.gateway <> 'offlinepay' OR p.pay_evidence IS NULL OR p.pay_evidence = '')"
            . " AND NOT (p.gateway = 'cod' AND o.status = 'awaiting_confirmation' AND COALESCE(o.pay_id, '') = 'cod')"
            . " ORDER BY p.id ASC LIMIT " . $limit);

        $providers = $this->queryProviders();
        $closed = 0;
        $scanned = 0;
        $nextCursor = 0;
        while ($payment = DB::fetchAssoc($query)) {
            $scanned++;
            $nextCursor = (int) $payment['id'];
            $gateway = (string) $payment['gateway'];
            if (isset($providers[$gateway])) {
                $result = $this->queryPayment($payment, $providers[$gateway], $source, 'expiry');
                if (!$result) {
                    continue;
                }
                if ($result->getStatus() !== PaymentQueryResult::PENDING) {
                    if ($this->applyQueryResult($payment, $result, true) === 'closed') {
                        $closed++;
                    }
                    continue;
                }
            }

            if ($this->paymentService->expireAttempt((string) $payment['payment_sn'])) {
                $closed++;
            }
        }
        if ($scanned < $limit) {
            $nextCursor = 0;
        }
        return $closed;
    }

    /**
     * 补做支付已到账但订单还未推进的记录。
     *
     * @param int $limit 批次上限
     * @param string $source 运行来源
     * @param int $cursor 本轮起始游标，更新为下一轮游标
     * @return int 推进的订单数
     */
    private function finalizeCapturedOrders($limit, $source, &$cursor)
    {
        $orders = DB::tableName('order');
        $payments = DB::tableName('order_payment');
        $refunds = DB::tableName('order_refund');
        $paid = "(SELECT SUM(p.amount) FROM {$payments} p WHERE p.order_id = o.id AND p.status IN ('succeeded','partial_refunded','refunded'))";
        $surplus = "(SELECT SUM(r.amount) FROM {$refunds} r WHERE r.order_id = o.id AND r.aftersale_id = 0)";
        $due = "CASE WHEN COALESCE(o.currency_code, '') <> '' THEN COALESCE(o.currency_order_amount, o.order_amount) ELSE o.order_amount END";
        $query = DB::query("SELECT o.id, o.order_sn FROM {$orders} o WHERE o.status IN ('pending','awaiting_confirmation')"
            . ' AND o.id > ' . (int) $cursor
            . " AND {$paid} > 0 AND {$paid} - COALESCE({$surplus}, 0) >= {$due}"
            . " ORDER BY o.id ASC LIMIT " . (int) $limit);

        $finalized = 0;
        $scanned = 0;
        while ($order = DB::fetchAssoc($query)) {
            $scanned++;
            $cursor = (int) $order['id'];
            if ($this->paymentService->tryFinalizeOrder($order['order_sn'], 'system', 0, 'payment reconciliation')) {
                $finalized++;
            } else {
                Log::orderEvent('payment_deferred', array('order_sn' => $order['order_sn'], 'source' => $source, 'reason' => 'order_finalize_failed'), 'warning');
            }
        }
        if ($scanned < $limit) {
            $cursor = 0;
        }
        return $finalized;
    }

    /**
     * 过滤已安装且支持查单的渠道。
     *
     * @return array 以渠道标识为键的支付插件
     */
    private function queryProviders()
    {
        $registry = $this->resolvePaymentRegistry();
        if ($registry === null || !DB::tableExist('plugin')) {
            return array();
        }
        $group = $registry->payment();
        if (!is_object($group) || !method_exists($group, 'provider')) {
            return array();
        }

        $providers = array();
        foreach ((array) DB::table('plugin')->where('plugin_group', 'payment')->field('slug')->select() as $row) {
            $slug = (string) $row['slug'];
            $provider = $group->provider($slug);
            if (is_object($provider) && method_exists($provider, 'query')) {
                $providers[$slug] = $provider;
            }
        }
        return $providers;
    }

    /**
     * 查询单笔第三方支付状态。
     *
     * @param array $payment 支付记录
     * @param object $provider 查询渠道
     * @param string $source 运行来源
     * @param string $stage 运行阶段
     * @return PaymentQueryResult|null 渠道查询结果
     */
    private function queryPayment(array $payment, $provider, $source, $stage)
    {
        try {
            $result = $provider->query(new PaymentQueryRequest((string) $payment['gateway'], (string) $payment['payment_sn']));
            if ($result instanceof PaymentQueryResult) {
                return $result;
            }
        } catch (\Exception $e) {
        } catch (\Throwable $e) {
        }
        Log::orderEvent('payment_query_deferred', array(
            'source' => $source,
            'stage' => $stage,
            'order_sn' => (string) $payment['order_sn'],
            'payment_sn' => (string) $payment['payment_sn'],
            'gateway' => (string) $payment['gateway'],
        ), 'warning');
        return null;
    }

    /**
     * 把单次 query 结果映射到本地状态机；返回命中的 stats bucket 名。
     *
     * @param array $payment 支付记录
     * @param PaymentQueryResult $result
     * @param bool $expired 是否正处理到期尝试
     * @return string succeeded|closed|failed|pending|skipped
     */
    private function applyQueryResult(array $payment, PaymentQueryResult $result, $expired = false)
    {
        $paymentSn = (string) $payment['payment_sn'];
        $pending = (string) $payment['status'] === PaymentStatus::PENDING;
        $rawData = $result->getRawData();
        $rawCallback = $this->encodeRaw($rawData);

        switch ($result->getStatus()) {
            case PaymentQueryResult::SUCCEEDED:
                $txn = $result->getTransactionId();
                if ($txn === '' || $result->getPaidAmount() === null || $result->getCurrency() === '') {
                    Log::orderEvent('payment_query_deferred', array('payment_sn' => $paymentSn, 'reason' => 'missing_capture_details'), 'warning');
                    return 'skipped';
                }
                return $this->paymentService->markSucceeded(
                    $paymentSn,
                    $txn,
                    $rawCallback,
                    $result->getPaidAmount(),
                    $result->getCurrency(),
                    'system',
                    0,
                    'payment reconciliation'
                )
                    ? 'succeeded'
                    : 'skipped';

            case PaymentQueryResult::CLOSED:
                return $pending && $this->paymentService->markClosed($paymentSn, 'gateway closed', $rawCallback)
                    ? 'closed'
                    : 'skipped';

            case PaymentQueryResult::NOT_FOUND:
                return $pending && $expired && $this->paymentService->expireAttempt($paymentSn) ? 'closed' : 'skipped';

            case PaymentQueryResult::FAILED:
                return $pending && $this->paymentService->markFailed($paymentSn, 'gateway failed', $rawCallback)
                    ? 'failed'
                    : 'skipped';

            case PaymentQueryResult::PENDING:
                if ($pending && $rawCallback !== '') {
                    $this->paymentService->recordCallback($paymentSn, $rawCallback);
                }
                return 'pending';
        }

        return 'skipped';
    }

    /**
     * 把第三方原文格式化为 raw_callback 字符串（JSON 优先 / 序列化兜底）。
     *
     * @param mixed $data
     * @return string
     */
    private function encodeRaw($data)
    {
        if (is_string($data)) {
            return $data;
        }
        if (empty($data)) {
            return '';
        }
        if (function_exists('json_encode')) {
            $encoded = json_encode($data, JSON_UNESCAPED_UNICODE);
            return $encoded === false ? '' : $encoded;
        }
        return serialize($data);
    }

    /**
     * 按需解析 plugin 支付注册表（未安装 plugin 模块时返回 null）。
     *
     * @return object|null
     */
    private function resolvePaymentRegistry()
    {
        $registry = Module::make('plugin.registry_aggregator');
        if (!is_object($registry) || !method_exists($registry, 'payment')) {
            return null;
        }
        return $registry;
    }

}
