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

namespace Dou\Core\Service\Payment;

use Dou\Core\Domain\Order\OrderPolicy;
use Dou\Core\Domain\Order\OrderStatus;
use Dou\Core\Domain\Payment\PaymentStatus;
use Dou\Core\Facade\DB;
use Dou\Core\Infra\Log\Log;
use Dou\Core\Service\BaseService;
use Dou\Core\Service\Order\OrderCheckoutOptions;
use Dou\Core\Service\Order\OrderStatusTransition;
use Dou\Core\Service\User\UserStatsService;
use Dou\Core\Service\Wallet\WalletService;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 单笔支付尝试的台账服务。
 *
 * 一个订单可能有多次支付尝试（用户付款失败重试 / 切换网关 / 离线付款多次提交）；
 * 每次 `createForOrder()` 都会落一行 dou_order_payment，作为第三方网关侧的 out_trade_no。
 *
 * 状态机：参见 {@see PaymentStatus}。
 *
 * Webhook 幂等：
 * - DB 层 UNIQUE KEY `gateway_txn` 保证相同 (gateway, transaction_id) 不会落多行
 * - {@see markSucceeded()} 内置幂等：已成功的 payment 直接返回 true，不再触发订单联动
 *
 * 联动订单：payment 成功后由本服务调用 {@see OrderStatusTransition::changeStatus}
 * 把对应订单推进到 PAID；订单端的状态机保证只有合法迁移会生效。
 */
class PaymentService extends BaseService
{
    /** @var PaymentSnGenerator */
    private $snGenerator;

    /** @var OrderStatusTransition */
    private $orderStatusTransition;

    /** @var WalletService */
    private $wallet;

    /** @var UserStatsService */
    private $userStats;

    /** 金额比较容差：避免 decimal(10,2) 浮点误差导致「已付满」判定漏判。 */
    const AMOUNT_EPSILON = 0.005;

    /**
     * @param PaymentSnGenerator $snGenerator
     * @param OrderStatusTransition $orderStatusTransition
     * @param WalletService $wallet 余额台账服务（混合支付的钱包腿）
     * @param UserStatsService $userStats 会员统计（待结算钱包腿结算时读取可用余额）
     */
    public function __construct(
        PaymentSnGenerator $snGenerator,
        OrderStatusTransition $orderStatusTransition,
        WalletService $wallet,
        UserStatsService $userStats
    ) {
        $this->snGenerator = $snGenerator;
        $this->orderStatusTransition = $orderStatusTransition;
        $this->wallet = $wallet;
        $this->userStats = $userStats;
    }

    /**
     * 为订单创建一行 pending 状态的 payment。
     *
     * @param int $orderId
     * @param string $orderSn
     * @param string $gateway 支付插件 slug（pay_id）
     * @param mixed $amount 本次支付金额（订单币）
     * @param int $expiredAt 0 表示不主动过期（仍可被 reconcile 兜底）
     * @param string $currencyCode 订单币种；空表示基准币历史行为
     * @param mixed $baseAmount 基准币等值金额；null 表示与 amount 相同（基准币订单）
     * @param array $requestData 渠道下单快照
     * @return array{id:int, payment_sn:string}
     */
    public function createForOrder($orderId, $orderSn, $gateway, $amount, $expiredAt = 0, $currencyCode = '', $baseAmount = null, array $requestData = array())
    {
        if ((string) $gateway === 'wallet') {
            throw new \InvalidArgumentException('wallet payment disabled');
        }
        $paymentSn = $this->snGenerator->generate();
        $data = array(
            'payment_sn' => $paymentSn,
            'order_id' => (int) $orderId,
            'order_sn' => (string) $orderSn,
            'gateway' => (string) $gateway,
            'currency_code' => strtoupper(trim((string) $currencyCode)),
            'amount' => round((float) $amount, 2),
            'base_amount' => $baseAmount === null ? round((float) $amount, 2) : round((float) $baseAmount, 2),
            'status' => PaymentStatus::PENDING,
            'expired_at' => ((int) $expiredAt > 0) ? date('Y-m-d H:i:s', (int) $expiredAt) : null,
            'created_at' => date('Y-m-d H:i:s'),
        );
        if ($requestData) {
            $data['raw_request'] = json_encode($requestData, JSON_UNESCAPED_UNICODE);
        }
        if (!DB::table('order_payment')->data($data)->insert()) {
            throw new \RuntimeException('payment attempt insert failed');
        }

        return array(
            'id' => (int) DB::insertId(),
            'payment_sn' => $paymentSn,
        );
    }

    /**
     * 锁定订单并创建或复用同一客户端的支付尝试。
     *
     * @param int $userId 会员编号
     * @param string $orderSn 订单编号
     * @param string $gateway 支付方式
     * @param string $client 客户端
     * @return array|null 支付记录，已付满时 amount 为 0，无有效订单时返回 null
     */
    public function prepareAttempt($userId, $orderSn, $gateway, $client)
    {
        if ((string) $gateway === 'wallet') {
            return null;
        }
        return DB::transaction(function () use ($userId, $orderSn, $gateway, $client) {
            $order = DB::table('order')->where('order_sn', (string) $orderSn)
                ->where('user_id', (int) $userId)->lock('FOR UPDATE')->find();
            if (!$order || (string) $order['status'] !== OrderStatus::PENDING) {
                return null;
            }
            $remaining = $this->remainingAmount($order, true);
            if ($remaining <= 0) {
                return array('amount' => 0.0);
            }
            $deadline = OrderCheckoutOptions::payDeadline($order['created_at']);
            if ($deadline <= time()) {
                return null;
            }

            $ctx = currency()->contextForOrder($order);
            $candidates = (array) DB::table('order_payment')->where('order_id', (int) $order['id'])
                ->where('gateway', (string) $gateway)->where('status', PaymentStatus::PENDING)
                ->order('id DESC')->lock('FOR UPDATE')->select();
            foreach ($candidates as $candidate) {
                $data = $this->requestData($candidate);
                if (isset($data['client']) && (string) $data['client'] === $client
                    && (string) $candidate['currency_code'] === $ctx['code']
                    && abs((float) $candidate['amount'] - $remaining) < self::AMOUNT_EPSILON
                    && (!empty($candidate['expired_at']) && strtotime($candidate['expired_at']) > time())) {
                    $candidate['reused'] = true;
                    return $candidate;
                }
            }

            if (!\Dou\Core\Service\Vip\VipOrderSnapshot::canStartPayment($order)) {
                return null;
            }

            $payment = $this->createForOrder(
                (int) $order['id'], (string) $order['order_sn'], $gateway, $remaining, $deadline,
                $ctx['code'], currency()->toBase($remaining, $ctx), array('client' => $client)
            );
            $payment['amount'] = $remaining;
            $payment['currency_code'] = $ctx['code'];
            $payment['expired_at'] = date('Y-m-d H:i:s', $deadline);
            $payment['reused'] = false;
            return $payment;
        });
    }

    /**
     * 读取支付尝试中已有的下单信息。
     *
     * @param array $payment 支付记录
     * @return array 下单快照
     */
    public function requestData(array $payment)
    {
        $data = isset($payment['raw_request']) ? json_decode((string) $payment['raw_request'], true) : null;
        return is_array($data) ? $data : array();
    }

    /**
     * 写入渠道下单信息，保留已存在的客户端及交易绑定。
     *
     * @param string $paymentSn 支付流水号
     * @param array $details 新增下单字段
     * @return bool 是否已保存
     */
    public function saveRequestData($paymentSn, array $details)
    {
        return DB::transaction(function () use ($paymentSn, $details) {
            $payment = DB::table('order_payment')->where('payment_sn', $paymentSn)->lock('FOR UPDATE')->find();
            if (!$payment || (string) $payment['status'] !== PaymentStatus::PENDING) {
                return false;
            }
            $data = $this->requestData($payment);
            return DB::table('order_payment')->where('id', (int) $payment['id'])->data(array(
                'raw_request' => json_encode($data + $details, JSON_UNESCAPED_UNICODE),
            ))->update() !== false;
        });
    }

    /**
     * 按 payment_sn 查找。
     *
     * @param string $paymentSn
     * @return array|null
     */
    public function findBySn($paymentSn)
    {
        if ((string) $paymentSn === '') {
            return null;
        }
        $row = DB::table('order_payment')->where('payment_sn', $paymentSn)->find();
        return $row ? $row : null;
    }

    /**
     * 按 gateway + transaction_id 查找（webhook 二次确认幂等用）。
     *
     * @param string $gateway
     * @param string $transactionId
     * @return array|null
     */
    public function findByGatewayTxn($gateway, $transactionId)
    {
        if ((string) $gateway === '' || (string) $transactionId === '') {
            return null;
        }
        $row = DB::table('order_payment')
            ->where('gateway', $gateway)
            ->where('transaction_id', $transactionId)
            ->find();
        return $row ? $row : null;
    }

    /**
     * 取订单当前最新的活跃 payment（status=pending）。
     *
     * @param int $orderId
     * @return array|null
     */
    public function findActivePending($orderId)
    {
        // 待结算钱包腿只是混合支付意向，不是可复用的网关支付尝试，必须排除
        $row = DB::table('order_payment')
            ->where('order_id', (int) $orderId)
            ->where('gateway', '<>', 'wallet')
            ->where('status', PaymentStatus::PENDING)
            ->order('id DESC')
            ->find();
        return $row ? $row : null;
    }

    /**
     * 取订单当前最新一条「带付款凭证」的 pending payment；无凭证时回退到最新 pending。
     *
     * 线下付款多次提交凭证可能留下多条 pending，管理员审核应以实际带凭证的那条为准。
     *
     * @param int $orderId
     * @return array|null
     */
    public function findActivePendingWithEvidence($orderId)
    {
        $row = DB::table('order_payment')
            ->where('order_id', (int) $orderId)
            ->where('gateway', '<>', 'wallet')
            ->where('status', PaymentStatus::PENDING)
            ->where('pay_evidence', '<>', '')
            ->order('id DESC')
            ->find();

        return $row ? $row : $this->findActivePending($orderId);
    }

    /**
     * 确认支付并按订单剩余应付分配款项，超额或迟到款另登记待退款。
     *
     * @param string $paymentSn 支付流水号
     * @param string $transactionId 第三方网关流水号
     * @param string $rawCallback 渠道回调原文
     * @param mixed $paidAmount 网关实际支付金额，人工确认时为空
     * @param string $currency 网关币种
     * @param string $operatorType 操作人类型
     * @param int $operatorId 操作人编号
     * @param string $reason 收款确认说明
     * @return bool 核验与入账是否完成
     */
    public function markSucceeded($paymentSn, $transactionId, $rawCallback = '', $paidAmount = null, $currency = '', $operatorType = 'webhook', $operatorId = 0, $reason = '')
    {
        $payment = $this->findBySn($paymentSn);
        if (!$payment) {
            Log::orderEvent('payment_rejected', array('payment_sn' => $paymentSn, 'reason' => 'payment_not_found'), 'warning');
            return false;
        }

        $orderId = (int) $payment['order_id'];
        $orderSn = (string) $payment['order_sn'];
        $gateway = (string) $payment['gateway'];
        $context = array('order_sn' => $orderSn, 'payment_sn' => $paymentSn, 'gateway' => $gateway);
        $transactionId = (string) $transactionId;
        $paymentCurrency = strtoupper(trim((string) $payment['currency_code']));
        $gatewayCurrency = strtoupper(trim((string) $currency));
        $manualPayment = in_array($gateway, array('offlinepay', 'cod'), true);
        if ((!$manualPayment && ($transactionId === '' || $paidAmount === null || $gatewayCurrency === ''))
            || ($gatewayCurrency !== '' && $paymentCurrency !== '' && $paymentCurrency !== $gatewayCurrency)
            || ($paidAmount !== null && (!is_numeric($paidAmount) || !is_finite((float) $paidAmount)
                || abs(round((float) $paidAmount, 2) - (float) $payment['amount']) > self::AMOUNT_EPSILON))) {
            Log::orderEvent('payment_rejected', $context + array('reason' => 'amount_or_currency_mismatch'), 'warning');
            return false;
        }

        try {
            $result = DB::transaction(function () use ($payment, $orderId, $orderSn, $gateway, $transactionId, $rawCallback, $operatorType, $manualPayment) {
                $order = DB::table('order')->where('id', $orderId)->lock('FOR UPDATE')->find();
                $locked = DB::table('order_payment')->where('id', (int) $payment['id'])->lock('FOR UPDATE')->find();
                if (!$order || !$locked
                    || (!empty($locked['transaction_id']) && (string) $locked['transaction_id'] !== $transactionId)) {
                    return false;
                }
                $status = (string) $order['status'];
                $paymentStatus = (string) $locked['status'];
                if (in_array($paymentStatus, array(PaymentStatus::SUCCEEDED, PaymentStatus::PARTIAL_REFUNDED, PaymentStatus::REFUNDED), true)) {
                    return array('duplicate' => true, 'finalize' => in_array($status, array(OrderStatus::PENDING, OrderStatus::AWAITING_CONFIRMATION), true)
                        && $this->remainingAmount($order, true) <= 0);
                }
                if (!PaymentStatus::canTransit($paymentStatus, PaymentStatus::SUCCEEDED)) {
                    return false;
                }

                if ($manualPayment && ($paymentStatus !== PaymentStatus::PENDING || $status !== OrderStatus::AWAITING_CONFIRMATION
                    || (string) $order['pay_id'] !== $gateway || !in_array($operatorType, array('admin', 'work'), true)
                    || ($gateway === 'offlinepay' && empty($locked['pay_evidence']))
                    || ($gateway === 'cod' && (!OrderPolicy::canUseCod($order['module']) || empty($order['shipped_at']))))) {
                    return false;
                }

                $receivable = $status === OrderStatus::PENDING
                    || ($status === OrderStatus::AWAITING_CONFIRMATION && ($manualPayment || (string) $order['pay_id'] !== 'cod'));
                $amount = round((float) $locked['amount'], 2);
                $remaining = $this->remainingAmount($order, true);
                $accepted = $receivable ? min($amount, $remaining) : 0.0;
                $surplus = round($amount - $accepted, 2);
                $data = array(
                    'status' => PaymentStatus::SUCCEEDED,
                    'transaction_id' => $transactionId === '' ? null : $transactionId,
                    'paid_at' => date('Y-m-d H:i:s'),
                );
                if ((string) $rawCallback !== '') {
                    $data['raw_callback'] = (string) $rawCallback;
                }

                if (DB::table('order_payment')->where('id', (int) $locked['id'])->data($data)->update() === false) {
                    throw new \RuntimeException('payment confirmation write failed');
                }
                $base = isset($locked['base_amount']) && (float) $locked['base_amount'] > 0
                    ? (float) $locked['base_amount']
                    : currency()->toBase($amount, currency()->contextForOrder($order));
                if (DB::table('order')->where('id', $orderId)->exp('gateway_paid', '+', $base) === false) {
                    throw new \RuntimeException('payment order total write failed');
                }
                if ($accepted > 0 && DB::table('order')->where('id', $orderId)->data(array('pay_id' => $gateway))->update() === false) {
                    throw new \RuntimeException('payment method write failed');
                }
                if ($surplus > self::AMOUNT_EPSILON
                    && $this->createRefundRequest($orderId, $orderSn, (int) $locked['id'], $gateway, $surplus, $receivable ? 'overpaid' : 'late_payment_' . $status) === '') {
                    throw new \RuntimeException('payment surplus refund insert failed');
                }

                return array(
                    'duplicate' => false,
                    'finalize' => $receivable && $accepted + self::AMOUNT_EPSILON >= $remaining,
                    'surplus' => $surplus,
                );
            });
        } catch (\Exception $e) {
            Log::orderEvent('payment_deferred', $context + array('reason' => 'capture_write_failed'), 'error');
            return false;
        } catch (\Throwable $e) {
            Log::orderEvent('payment_deferred', $context + array('reason' => 'capture_write_failed'), 'error');
            return false;
        }

        if (!$result) {
            Log::orderEvent('payment_rejected', $context + array('reason' => 'payment_or_order_state'), 'warning');
            return false;
        }
        if (!$result['duplicate']) {
            Log::orderEvent('payment_confirmed', $context + array('operator_type' => $operatorType, 'operator_id' => $operatorId));
            if ($result['surplus'] > self::AMOUNT_EPSILON) {
                Log::orderEvent('payment_surplus', $context + array('amount' => $result['surplus']), 'warning');
            }
        }
        if ($result['finalize'] && !$this->tryFinalizeOrder($orderSn, $operatorType, $operatorId, $reason)) {
            Log::orderEvent('payment_deferred', $context + array('reason' => 'order_finalize_failed'), 'error');
            return false;
        }

        return true;
    }

    /**
     * 计算订单应付余额，排除作为异常资金登记的退款金额。
     *
     * @param array $order 订单记录
     * @param bool $currentRead 是否读取锁内最新数据
     * @return float 订单币种下的剩余应付
     */
    public function remainingAmount(array $order, $currentRead = false)
    {
        $orderId = $this->resolveOrderId($order);
        $payments = DB::table('order_payment')->where('order_id', $orderId)
            ->whereIn('status', array(PaymentStatus::SUCCEEDED, PaymentStatus::PARTIAL_REFUNDED, PaymentStatus::REFUNDED));
        $exceptions = DB::table('order_refund')->where('order_id', $orderId)->where('aftersale_id', 0);
        if ($currentRead) {
            $paid = 0.0;
            foreach ((array) $payments->field('amount')->lock('FOR UPDATE')->select() as $row) {
                $paid += (float) $row['amount'];
            }
            foreach ((array) $exceptions->field('amount')->lock('FOR UPDATE')->select() as $row) {
                $paid -= (float) $row['amount'];
            }
        } else {
            $paid = (float) $payments->sum('amount') - (float) $exceptions->sum('amount');
        }
        return max(0, round(currency()->orderAmount($order) - max(0, $paid), 2));
    }

    /**
     * 订单实收到账后推进状态，失败时保留支付流水供对账重试。
     *
     * @param string $orderSn 订单编号
     * @param string $operatorType 操作人类型
     * @param int $operatorId 操作人编号
     * @param string $reason 支付确认说明
     * @return bool 是否已经完成付款收尾
     */
    public function tryFinalizeOrder($orderSn, $operatorType = 'system', $operatorId = 0, $reason = '')
    {
        $effects = array();
        try {
            $finalized = DB::transaction(function () use ($orderSn, $operatorType, $operatorId, $reason, &$effects) {
                $order = DB::table('order')->where('order_sn', (string) $orderSn)->lock('FOR UPDATE')->find();
                if (!$order) {
                    return false;
                }
                $status = (string) $order['status'];
                if (in_array($status, array(OrderStatus::PAID, OrderStatus::COMPLETED), true)) {
                    return true;
                }
                $allowedFrom = array(OrderStatus::PENDING, OrderStatus::AWAITING_CONFIRMATION);
                if (!in_array($status, $allowedFrom, true) || $this->remainingAmount($order, true) > 0) {
                    return false;
                }
                if (!$this->orderStatusTransition->changeStatus($orderSn, OrderStatus::PAID, $operatorType, $operatorId, '', $reason, $effects, $allowedFrom)) {
                    return false;
                }
                $this->closePendingForOrder($orderSn, 'order finalized');
                return true;
            });
        } catch (\Exception $e) {
            return false;
        } catch (\Throwable $e) {
            return false;
        }

        foreach ($effects as $effect) {
            $effect();
        }
        return $finalized;
    }

    /**
     * 关闭订单下仍 pending 的支付尝试（订单已付 / 已取消时调用）。
     *
     * @param string $orderSn
     * @param string $reason
     * @param int $exceptPaymentId 保留的 payment id（通常为刚成功的腿）
     * @return int 关闭数量
     */
    public function closePendingForOrder($orderSn, $reason = '', $exceptPaymentId = 0)
    {
        $orderSn = (string) $orderSn;
        if ($orderSn === '') {
            return 0;
        }

        $rows = (array) DB::table('order_payment')
            ->where('order_sn', $orderSn)
            ->where('status', PaymentStatus::PENDING)
            ->order('id ASC')
            ->select();

        $closed = 0;
        foreach ($rows as $row) {
            if ((int) $row['id'] === (int) $exceptPaymentId) {
                continue;
            }
            try {
                if ($this->markClosed((string) $row['payment_sn'], $reason)) {
                    $closed++;
                }
            } catch (\Exception $e) {
                Log::orderEvent('payment_deferred', array(
                    'payment_sn' => (string) $row['payment_sn'],
                    'order_sn' => $orderSn,
                    'reason' => 'pending_close_failed',
                ), 'error');
            }
        }

        return $closed;
    }

    /**
     * 关闭订单下仍 pending 的钱包意向腿（不扣款）。
     *
     * 用于线下凭证已按全额上传、此前遗留的钱包意向不再参与的清理场景。
     *
     * @param string $orderSn
     * @param string $reason
     * @return int 关闭数量
     */
    public function closePendingWalletIntents($orderSn, $reason = '')
    {
        $orderSn = (string) $orderSn;
        if ($orderSn === '') {
            return 0;
        }

        $rows = (array) DB::table('order_payment')
            ->where('order_sn', $orderSn)
            ->where('gateway', 'wallet')
            ->where('status', PaymentStatus::PENDING)
            ->order('id ASC')
            ->select();

        $closed = 0;
        foreach ($rows as $row) {
            try {
                if ($this->markClosed((string) $row['payment_sn'], $reason !== '' ? $reason : 'wallet intent closed')) {
                    $closed++;
                }
            } catch (\Exception $e) {
                Log::orderEvent('payment_deferred', array(
                    'payment_sn' => (string) $row['payment_sn'],
                    'order_sn' => $orderSn,
                    'reason' => 'wallet_intent_close_failed',
                ), 'error');
            }
        }

        return $closed;
    }

    /**
     * 已取消订单中已实际收到的网关资金登记待退款。
     *
     * @param string $orderSn 订单编号
     * @param string $reason 取消原因
     * @return int 新登记的退款笔数
     */
    public function refundCapturedLegsOnCancel($orderSn, $reason = '')
    {
        return $this->refundCancelledPayments($orderSn, $reason, false);
    }

    /**
     * 退回已取消订单的已支付储值。
     *
     * @param string $orderSn 订单编号
     * @return int 新登记的退款笔数
     */
    public function refundWalletPaymentOnCancel($orderSn)
    {
        return $this->refundCancelledPayments($orderSn, 'wallet', true);
    }

    /**
     * 按原支付流水处理取消后的剩余资金。
     *
     * @param string $orderSn 订单编号
     * @param string $reason 取消原因
     * @param bool $wallet 是否处理储值退回
     * @return int 新登记的退款笔数
     */
    private function refundCancelledPayments($orderSn, $reason, $wallet)
    {
        return DB::transaction(function () use ($orderSn, $reason, $wallet) {
            $order = DB::table('order')->where('order_sn', (string) $orderSn)->lock('FOR UPDATE')->find();
            if (!$order || (string) $order['status'] !== OrderStatus::CANCELLED) {
                return 0;
            }
            $orderId = (int) $order['id'];
            $legs = (array) DB::table('order_payment')->where('order_id', $orderId)
                ->where('gateway', $wallet ? '=' : '<>', 'wallet')
                ->whereIn('status', array(PaymentStatus::SUCCEEDED, PaymentStatus::PARTIAL_REFUNDED))
                ->order('id ASC')->lock('FOR UPDATE')->select();
            $count = 0;
            foreach ($legs as $leg) {
                $paymentId = (int) $leg['id'];
                $reserved = (float) DB::table('order_refund')->where('order_payment_id', $paymentId)
                    ->whereIn('status', array('pending', 'succeeded'))->sum('amount');
                $amount = round((float) $leg['amount'] - $reserved, 2);
                if ($amount <= 0) {
                    continue;
                }

                $status = $wallet ? 'succeeded' : 'pending';
                if ($wallet) {
                    $userId = (int) $order['user_id'];
                    if (!$this->wallet->createMoney($userId, 'user', $userId, 'order_refund', $amount, $orderSn, 0, 'order_refund', 0, '', '')) {
                        throw new \RuntimeException('wallet refund failed');
                    }
                }
                if ($this->createRefundRequest($orderId, $orderSn, $paymentId, (string) $leg['gateway'], $amount, 'cancel_' . $reason, $status) === '') {
                    throw new \RuntimeException('cancel refund insert failed');
                }
                if ($wallet && DB::table('order_payment')->where('id', $paymentId)
                    ->data(array('status' => PaymentStatus::REFUNDED))->update() === false) {
                    throw new \RuntimeException('cancel wallet payment update failed');
                }
                $count++;
            }
            if ($wallet && $count > 0 && DB::table('order')->where('id', $orderId)->data(array('wallet_paid' => 0))->update() === false) {
                throw new \RuntimeException('wallet paid amount update failed');
            }

            return $count;
        });
    }

    /**
     * 登记一笔非售后退款，调用方已锁定订单和对应支付流水。
     *
     * @param int $orderId 订单编号
     * @param string $orderSn 订单流水号
     * @param int $paymentId 支付记录编号
     * @param string $channel 原收款渠道
     * @param mixed $amount 退款金额
     * @param string $reason 登记原因
     * @param string $status 退款状态
     * @return string 退款流水号，写入失败时为空
     */
    private function createRefundRequest($orderId, $orderSn, $paymentId, $channel, $amount, $reason, $status = 'pending')
    {
        $amount = round((float) $amount, 2);
        if ($amount <= self::AMOUNT_EPSILON) {
            return '';
        }

        $refundSn = $this->snGenerator->generate();
        for ($attempt = 0; $attempt < 5 && DB::table('order_refund')->where('refund_sn', $refundSn)->exists(); $attempt++) {
            $refundSn = $this->snGenerator->generate();
        }
        $order = DB::table('order')->where('id', (int) $orderId)->find();
        $ctx = currency()->contextForOrder($order);
        $now = date('Y-m-d H:i:s');
        $inserted = DB::table('order_refund')->data(array(
            'refund_sn' => $refundSn,
            'order_id' => (int) $orderId,
            'aftersale_id' => 0,
            'order_payment_id' => (int) $paymentId,
            'channel' => (string) $channel,
            'currency_code' => $ctx['code'],
            'currency_rate' => $ctx['rate'],
            'currency_decimal' => $ctx['decimals'],
            'amount' => $amount,
            'base_amount' => currency()->toBase($amount, $ctx),
            'status' => $status,
            'raw_callback' => (string) $reason,
            'refunded_at' => $status === 'succeeded' ? $now : null,
            'created_at' => $now,
        ))->insert();

        return $inserted ? $refundSn : '';
    }

    /**
     * 订单当前可退金额：成功支付腿合计 − pending/succeeded 退款合计。
     *
     * 售后审核、工作台处理与自动流转统一使用该口径，避免“审批金额大于实际可退额”导致退款卡住。
     *
     * @param int $orderId
     * @return float
     */
    public function availableRefundAmount($orderId)
    {
        $orderId = (int) $orderId;
        if ($orderId <= 0) {
            return 0.0;
        }
        $totalPaid = (float) DB::table('order_payment')
            ->where('order_id', $orderId)
            ->where('status', 'IN', array(PaymentStatus::SUCCEEDED, PaymentStatus::PARTIAL_REFUNDED, PaymentStatus::REFUNDED))
            ->sum('amount');
        $reserved = (float) DB::table('order_refund')->where('order_id', $orderId)->where('aftersale_id', 0)->sum('amount');
        $reserved += (float) DB::table('order_refund')
            ->where('order_id', $orderId)
            ->where('aftersale_id', '>', 0)
            ->where('status', 'IN', array('pending', 'succeeded'))
            ->sum('amount');
        $available = round($totalPaid - $reserved, 2);

        return $available > 0 ? $available : 0.0;
    }

    /**
     * 售后退款分账：按 dou_order_payment 的成功支付腿，gateway 优先、wallet 在后，
     * 把 $refundAmount 拆到各腿并落 dou_order_refund。
     *
     * 渠道处理（小微商城现实约束：网关插件无统一退款 API）：
     * - wallet 腿：同步退回会员余额（createMoney 正向），dou_order_refund.status=succeeded，
     *   并把该支付腿标 REFUNDED / PARTIAL_REFUNDED。
     * - gateway 腿：只落 dou_order_refund.status=pending（退款申请），实际退款由管理员在
     *   网关后台手工完成后调 {@see markRefundSucceeded} 收尾；此时不改支付腿状态。
     *
     * 幂等：每腿可退额 = 腿金额 − 该腿已 succeeded 的退款合计；可重复调用补退剩余。
     *
     * @param string $orderSn
     * @param mixed $refundAmount 本次拟退总额（>0）
     * @param int $aftersaleId 关联售后单（0 表示非售后退款）
     * @param string $operatorType
     * @param int $operatorId
     * @return array ['succeeded_amount'=>float, 'pending_amount'=>float, 'refund_sns'=>array]
     */
    public function refundOrder($orderSn, $refundAmount, $aftersaleId = 0, $operatorType = 'admin', $operatorId = 0)
    {
        $orderSn = (string) $orderSn;
        $remaining = round((float) $refundAmount, 2);
        $result = array('succeeded_amount' => 0.0, 'pending_amount' => 0.0, 'refund_sns' => array());
        if ($orderSn === '' || $remaining <= 0) {
            return $result;
        }

        $order = DB::table('order')->where('order_sn', $orderSn)->find();
        if (!$order) {
            return $result;
        }
        if (!OrderPolicy::isRefundable(isset($order['module']) ? $order['module'] : '')) {
            Log::orderEvent('refund_rejected', array(
                'order_sn' => $orderSn,
                'module' => isset($order['module']) ? (string) $order['module'] : '',
                'reason' => 'module_not_refundable',
            ), 'warning');
            return $result;
        }
        $orderId = $this->resolveOrderId($order);
        if ($orderId <= 0) {
            return $result;
        }
        $userId = (int) $order['user_id'];
        $ctx = currency()->contextForOrder($order);

        try {
            DB::beginTransaction();

            // 订单行锁串行化同一订单的退款，避免并发重复计算可退额
            if (!DB::table('order')->where('id', $orderId)->lock('FOR UPDATE')->value('id')) {
                throw new \Exception('order not found');
            }

            if ((int) $aftersaleId > 0) {
                // 订单锁之后锁售后：并发派发按最新台账重新计算批准余量。
                $aftersale = DB::table('aftersale')->where('id', (int) $aftersaleId)->lock('FOR UPDATE')->find();
                if (!$aftersale || (int) $aftersale['order_id'] !== $orderId
                    || (string) $aftersale['status'] !== 'refunding') {
                    throw new \Exception('aftersale not refundable');
                }
                $assigned = 0.0;
                $succeeded = 0.0;
                $refundRows = DB::table('order_refund')->where('aftersale_id', (int) $aftersaleId)
                    ->whereIn('status', array('pending', 'succeeded'))->lock('FOR UPDATE')->select();
                foreach ((array) $refundRows as $refundRow) {
                    $assigned += (float) $refundRow['amount'];
                    if ((string) $refundRow['status'] === 'succeeded') {
                        $succeeded += (float) $refundRow['amount'];
                    }
                }
                $assigned += max(0, (float) $aftersale['refunded_amount'] - $succeeded);
                $remaining = min($remaining, max(0, round((float) $aftersale['approved_amount'] - $assigned, 2)));
                if ($remaining <= self::AMOUNT_EPSILON) {
                    DB::commit();
                    return $result;
                }
            }

            // 成功支付腿，gateway 优先（wallet 排最后）
            $legs = (array) DB::table('order_payment')
                ->where('order_id', $orderId)
                ->where('status', 'IN', array(PaymentStatus::SUCCEEDED, PaymentStatus::PARTIAL_REFUNDED))
                ->order('id ASC')
                ->lock('FOR UPDATE')
                ->select();
            usort($legs, function ($a, $b) {
                $aw = ($a['gateway'] === 'wallet') ? 1 : 0;
                $bw = ($b['gateway'] === 'wallet') ? 1 : 0;
                return $aw - $bw;
            });

            // 订单级剩余可退额（与 availableRefundAmount 同一口径）
            $available = $this->availableRefundAmount($orderId);
            if ($available <= self::AMOUNT_EPSILON) {
                DB::commit();
                return $result;
            }
            if ($remaining > $available) {
                $remaining = $available;
            }

            foreach ($legs as $leg) {
                if ($remaining <= self::AMOUNT_EPSILON) {
                    break;
                }
                $legId = (int) $leg['id'];
                $legAmount = round((float) $leg['amount'], 2);
                $alreadyRefunded = round((float) DB::table('order_refund')
                    ->where('order_payment_id', $legId)
                    ->where('status', 'succeeded')
                    ->sum('amount'), 2);
                $pendingRefunded = round((float) DB::table('order_refund')
                    ->where('order_payment_id', $legId)
                    ->where('status', 'pending')
                    ->sum('amount'), 2);
                $failedSurplus = (float) DB::table('order_refund')->where('order_payment_id', $legId)
                    ->where('aftersale_id', 0)->where('status', 'failed')->sum('amount');
                $legRefundable = round($legAmount - $alreadyRefunded - $pendingRefunded - $failedSurplus, 2);
                if ($legRefundable <= self::AMOUNT_EPSILON) {
                    continue;
                }
                $alloc = ($remaining < $legRefundable) ? $remaining : $legRefundable;
                $alloc = round($alloc, 2);

                if ($leg['gateway'] === 'wallet') {
                    $refundSn = $this->snGenerator->generate();
                    $ok = $this->wallet->createMoney(
                        $userId,
                        (string) $operatorType,
                        (int) $operatorId,
                        'order_refund',
                        $alloc,
                        $orderSn,
                        0,
                        'order_refund',
                        (int) $aftersaleId,
                        lang('money_action_order_refund'),
                        ''
                    );
                    if (!$ok) {
                        throw new \Exception('wallet refund failed');
                    }
                    $refundId = DB::table('order_refund')->data(array(
                        'refund_sn' => $refundSn,
                        'order_id' => $orderId,
                        'aftersale_id' => (int) $aftersaleId,
                        'order_payment_id' => $legId,
                        'channel' => 'wallet',
                        'currency_code' => $ctx['code'],
                        'currency_rate' => $ctx['rate'],
                        'currency_decimal' => $ctx['decimals'],
                        'amount' => $alloc,
                        'base_amount' => currency()->toBase($alloc, $ctx),
                        'status' => 'succeeded',
                        'refunded_at' => date('Y-m-d H:i:s'),
                        'created_at' => date('Y-m-d H:i:s'),
                    ))->insert();
                    if (!$refundId) {
                        throw new \Exception('wallet refund record insert failed');
                    }
                    $newRefunded = round($alreadyRefunded + $alloc, 2);
                    $legUpdated = DB::table('order_payment')->where('id', $legId)->data(array(
                        'status' => ($newRefunded + self::AMOUNT_EPSILON >= $legAmount) ? PaymentStatus::REFUNDED : PaymentStatus::PARTIAL_REFUNDED,
                    ))->update();
                    if ($legUpdated === false) {
                        throw new \Exception('wallet payment leg update failed');
                    }
                    $result['succeeded_amount'] = round($result['succeeded_amount'] + $alloc, 2);
                    $result['refund_sns'][] = $refundSn;
                    $remaining = round($remaining - $alloc, 2);
                } else {
                    // 网关腿：登记 pending 退款申请，待人工 / 回调收尾
                    $refundSn = $this->snGenerator->generate();
                    $refundId = DB::table('order_refund')->data(array(
                        'refund_sn' => $refundSn,
                        'order_id' => $orderId,
                        'aftersale_id' => (int) $aftersaleId,
                        'order_payment_id' => $legId,
                        'channel' => (string) $leg['gateway'],
                        'currency_code' => $ctx['code'],
                        'currency_rate' => $ctx['rate'],
                        'currency_decimal' => $ctx['decimals'],
                        'amount' => $alloc,
                        'base_amount' => currency()->toBase($alloc, $ctx),
                        'status' => 'pending',
                        'created_at' => date('Y-m-d H:i:s'),
                    ))->insert();
                    if (!$refundId) {
                        throw new \Exception('gateway refund record insert failed');
                    }
                    $result['pending_amount'] = round($result['pending_amount'] + $alloc, 2);
                    $result['refund_sns'][] = $refundSn;
                    $remaining = round($remaining - $alloc, 2);
                }
            }

            // 按支付腿与已成功退款校准 wallet_paid，避免部分退款后快照虚高
            $walletLegTotal = (float) DB::table('order_payment')
                ->where('order_id', $orderId)
                ->where('gateway', 'wallet')
                ->where('status', 'IN', array(PaymentStatus::SUCCEEDED, PaymentStatus::PARTIAL_REFUNDED, PaymentStatus::REFUNDED))
                ->sum('amount');
            if ($walletLegTotal > 0 || $result['succeeded_amount'] > 0) {
                $walletRefunded = (float) DB::table('order_refund')
                    ->where('order_id', $orderId)
                    ->where('channel', 'wallet')
                    ->where('status', 'succeeded')
                    ->sum('amount');
                $walletNet = round($walletLegTotal - $walletRefunded, 2);
                if ($walletNet < 0) {
                    $walletNet = 0.0;
                }
                if (DB::table('order')->where('id', $orderId)->data(array('wallet_paid' => $walletNet))->update() === false) {
                    throw new \Exception('wallet_paid refund recalibration failed');
                }
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollback();
            Log::orderEvent('refund_deferred', array(
                'order_sn' => $orderSn,
                'amount' => $refundAmount,
                'aftersale_id' => (int) $aftersaleId,
                'reason' => 'refund_write_failed',
            ), 'error');
            return array('succeeded_amount' => 0.0, 'pending_amount' => 0.0, 'refund_sns' => array());
        }

        return $result;
    }

    /**
     * 收尾一笔 pending 的网关退款（管理员在网关后台退款完成后 / 网关退款回调）。
     *
     * @param string $refundSn
     * @param string $rawCallback
     * @return float 实际收尾金额（0=未命中 / 已收尾）
     */
    public function markRefundSucceeded($refundSn, $rawCallback = '')
    {
        $refundSn = (string) $refundSn;
        if ($refundSn === '') {
            return 0.0;
        }
        $refund = DB::table('order_refund')->where('refund_sn', $refundSn)->find();
        if (!$refund || (string) $refund['status'] !== 'pending') {
            return 0.0;
        }
        $legId = (int) $refund['order_payment_id'];

        try {
            DB::beginTransaction();

            if (!DB::table('order')->where('id', (int) $refund['order_id'])->lock('FOR UPDATE')->find()) {
                DB::rollback();
                return 0.0;
            }
            $leg = $legId > 0 ? DB::table('order_payment')->where('id', $legId)
                ->where('order_id', (int) $refund['order_id'])->lock('FOR UPDATE')->find() : null;
            $locked = DB::table('order_refund')
                ->where('id', (int) $refund['id'])
                ->lock('FOR UPDATE')
                ->find();
            if (!$locked || (string) $locked['status'] !== 'pending' || ($legId > 0 && !$leg)) {
                DB::rollback();
                return 0.0;
            }
            $amount = round((float) $locked['amount'], 2);

            $data = array(
                'status' => 'succeeded',
                'refunded_at' => date('Y-m-d H:i:s'),
            );
            if ((string) $rawCallback !== '') {
                $data['raw_callback'] = (string) $rawCallback;
            }
            if (DB::table('order_refund')->where('id', (int) $locked['id'])->data($data)->update() === false) {
                throw new \RuntimeException('refund confirmation write failed');
            }

            if ($leg) {
                $refundedSum = 0.0;
                $rows = (array) DB::table('order_refund')->where('order_payment_id', $legId)
                    ->where('status', 'succeeded')->lock('FOR UPDATE')->field('amount')->select();
                foreach ($rows as $row) {
                    $refundedSum += (float) $row['amount'];
                }
                if (DB::table('order_payment')->where('id', $legId)->data(array(
                    'status' => ($refundedSum + self::AMOUNT_EPSILON >= (float) $leg['amount']) ? PaymentStatus::REFUNDED : PaymentStatus::PARTIAL_REFUNDED,
                ))->update() === false) {
                    throw new \RuntimeException('refunded payment write failed');
                }
            }
            DB::commit();
        } catch (\Exception $e) {
            DB::rollback();
            Log::orderEvent('refund_deferred', array('refund_sn' => $refundSn, 'reason' => 'confirmation_write_failed'), 'error');
            return 0.0;
        } catch (\Throwable $e) {
            DB::rollback();
            Log::orderEvent('refund_deferred', array('refund_sn' => $refundSn, 'reason' => 'confirmation_write_failed'), 'error');
            return 0.0;
        }
        return $amount;
    }

    /**
     * 把 pending 退款标记为失败，释放该腿的可退额度供后续重试。
     *
     * @param string $refundSn
     * @param string $reason
     * @return bool
     */
    public function markRefundFailed($refundSn, $reason = '')
    {
        $refundSn = (string) $refundSn;
        if ($refundSn === '') {
            return false;
        }
        $refund = DB::table('order_refund')->where('refund_sn', $refundSn)->find();
        if (!$refund || (string) $refund['status'] !== 'pending') {
            return false;
        }

        $affected = DB::table('order_refund')
            ->where('id', (int) $refund['id'])
            ->where('status', 'pending')
            ->data(array(
                'status' => 'failed',
                'raw_callback' => (string) $reason,
            ))
            ->update();

        return $affected > 0;
    }

    /**
     * 把 payment 推进到 FAILED。
     *
     * @param string $paymentSn
     * @param string $message 失败原因（写日志）
     * @param string $rawCallback
     * @return bool
     */
    public function markFailed($paymentSn, $message = '', $rawCallback = '')
    {
        return $this->markTerminal($paymentSn, PaymentStatus::FAILED, $message, $rawCallback);
    }

    /**
     * 把 payment 推进到 CLOSED（超时关闭 / 第三方说已关闭）。
     *
     * @param string $paymentSn
     * @param string $message
     * @param string $rawCallback
     * @return bool
     */
    public function markClosed($paymentSn, $message = '', $rawCallback = '')
    {
        return $this->markTerminal($paymentSn, PaymentStatus::CLOSED, $message, $rawCallback);
    }

    /**
     * 关闭到期尝试，锁内保护待审核凭证及已选择的货到付款。
     *
     * @param string $paymentSn 支付流水号
     * @return bool 是否已关闭
     */
    public function expireAttempt($paymentSn)
    {
        $payment = $this->findBySn($paymentSn);
        if (!$payment) {
            return false;
        }
        return DB::transaction(function () use ($paymentSn, $payment) {
            $order = DB::table('order')->where('id', (int) $payment['order_id'])->lock('FOR UPDATE')->find();
            $locked = DB::table('order_payment')->where('id', (int) $payment['id'])->lock('FOR UPDATE')->find();
            if (!$order || !$locked || (string) $locked['status'] !== PaymentStatus::PENDING) {
                return false;
            }
            $gateway = (string) $locked['gateway'];
            if (($gateway === 'offlinepay' && !empty($locked['pay_evidence']))
                || ($gateway === 'cod' && (string) $order['status'] === OrderStatus::AWAITING_CONFIRMATION && (string) $order['pay_id'] === 'cod')) {
                return false;
            }
            return $this->markClosed($paymentSn, 'payment expired');
        });
    }

    /**
     * 写入回调原文（不改状态），webhook 多次到达 / 状态未迁移时记录原文。
     *
     * @param string $paymentSn
     * @param string $rawCallback
     * @return bool
     */
    public function recordCallback($paymentSn, $rawCallback)
    {
        if ((string) $paymentSn === '') {
            return false;
        }
        return DB::table('order_payment')
            ->where('payment_sn', $paymentSn)
            ->where('status', PaymentStatus::PENDING)
            ->data(array('raw_callback' => (string) $rawCallback))
            ->update() !== false;
    }

    /**
     * 写入离线付款凭证路径。
     *
     * @param string $paymentSn
     * @param string $payEvidencePath
     * @return bool
     */
    public function attachPayEvidence($paymentSn, $payEvidencePath)
    {
        if ((string) $paymentSn === '' || (string) $payEvidencePath === '') {
            return false;
        }
        $updated = DB::table('order_payment')
            ->where('payment_sn', $paymentSn)
            ->where('status', PaymentStatus::PENDING)
            ->where('gateway', 'offlinepay')
            ->data(array('pay_evidence' => (string) $payEvidencePath))
            ->update();
        return $updated !== false && $updated > 0;
    }

    /**
     * 按订单取全部 payment 历史（管理后台展示用）。
     *
     * @param int $orderId
     * @return array
     */
    public function listByOrder($orderId)
    {
        return (array) DB::table('order_payment')
            ->where('order_id', (int) $orderId)
            ->order('id ASC')
            ->select();
    }

    /**
     * 找该订单最新一行带凭证的 payment 路径（attachment file 名）。
     *
     * 用于前后台订单详情页面展示离线付款凭证图片。返回原始文件路径，
     * 调用方按需用 attachment()->url() 转链。
     *
     * @param int $orderId
     * @return string 没有时返回空串
     */
    public function findLatestPayEvidence($orderId)
    {
        $row = DB::table('order_payment')
            ->where('order_id', (int) $orderId)
            ->where('pay_evidence', '<>', '')
            ->order('id DESC')
            ->find();
        if (!$row || empty($row['pay_evidence'])) {
            return '';
        }
        return (string) $row['pay_evidence'];
    }

    /**
     * 终态迁移内部实现（FAILED / CLOSED 共享）。
     *
     * @param string $paymentSn
     * @param string $targetStatus
     * @param string $message
     * @param string $rawCallback
     * @return bool
     */
    private function markTerminal($paymentSn, $targetStatus, $message, $rawCallback)
    {
        $payment = $this->findBySn($paymentSn);
        if (!$payment) {
            return false;
        }
        if ($payment['status'] === $targetStatus) {
            return true;
        }
        if (!PaymentStatus::canTransit($payment['status'], $targetStatus)) {
            return false;
        }

        $data = array('status' => $targetStatus);
        if ((string) $rawCallback !== '') {
            $data['raw_callback'] = (string) $rawCallback;
        }
        $updated = DB::table('order_payment')
            ->where('id', (int) $payment['id'])
            ->where('status', (string) $payment['status'])
            ->data($data)
            ->update();
        if ($updated === false || $updated < 1) {
            return false;
        }

        Log::orderEvent('payment_status_changed', array(
            'order_sn' => (string) $payment['order_sn'],
            'payment_sn' => (string) $paymentSn,
            'gateway' => (string) $payment['gateway'],
            'from_status' => (string) $payment['status'],
            'to_status' => $targetStatus,
        ));
        return true;
    }

    /**
     * 解析 dou_order 主键：表列为 id，业务层字段名常为 order_id。
     *
     * @param array $order
     * @return int
     */
    private function resolveOrderId(array $order)
    {
        if (isset($order['id']) && (int) $order['id'] > 0) {
            return (int) $order['id'];
        }
        if (isset($order['order_id']) && (int) $order['order_id'] > 0) {
            return (int) $order['order_id'];
        }
        return 0;
    }

}
