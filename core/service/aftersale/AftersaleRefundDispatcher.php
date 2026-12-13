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

namespace Dou\Core\Service\Aftersale;

use Dou\Core\Domain\Aftersale\AftersaleStatus;
use Dou\Core\Domain\Aftersale\AftersaleType;
use Dou\Core\Domain\Order\OrderPolicy;
use Dou\Core\Domain\Order\OrderStatus;
use Dou\Core\Facade\DB;
use Dou\Core\Infra\Log\Log;
use Dou\Core\Service\BaseService;
use Dou\Core\Service\Order\OrderStatusTransition;
use Dou\Core\Service\Payment\PaymentService;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 售后退款派发：桥接 {@see PaymentService::refundOrder}（gateway 先于 wallet），
 * 并据实退金额推进售后单与订单的退款状态。
 *
 * 退款落定语义：
 * - wallet 腿同步退回，立即计入 aftersale.refunded_amount；
 * - gateway 腿仅登记 pending 退款申请，需管理员在网关后台完成后调
 *   {@see PaymentService::markRefundSucceeded}，再由 {@see settle} 收尾；
 * - aftersale.refunded_amount >= approved_amount 时售后单进 REFUNDED，
 *   订单据「整单已退合计 vs order_amount」进 REFUNDED / PARTIAL_REFUNDED。
 */
class AftersaleRefundDispatcher extends BaseService
{
    /** 金额比较容差。 */
    const AMOUNT_EPSILON = 0.005;

    /** @var PaymentService */
    private $payment;

    /** @var AftersaleStatusTransition */
    private $transition;

    /** @var OrderStatusTransition */
    private $orderTransition;

    /** @var AftersaleService */
    private $aftersaleService;

    /**
     * @param PaymentService $payment
     * @param AftersaleStatusTransition $transition
     * @param OrderStatusTransition $orderTransition
     * @param AftersaleService $aftersaleService
     */
    public function __construct(
        PaymentService $payment,
        AftersaleStatusTransition $transition,
        OrderStatusTransition $orderTransition,
        AftersaleService $aftersaleService
    ) {
        $this->payment = $payment;
        $this->transition = $transition;
        $this->orderTransition = $orderTransition;
        $this->aftersaleService = $aftersaleService;
    }

    /**
     * 触发售后退款：把售后单从 APPROVED / RECEIVED / REFUND_FAILED 推进到 REFUNDING 并派发退款。
     *
     * @param int $aftersaleId
     * @param string $operatorType
     * @param int $operatorId
     * @param string $ip
     * @return bool
     */
    public function dispatch($aftersaleId, $operatorType = 'admin', $operatorId = 0, $ip = '')
    {
        return $this->withLockedAftersale($aftersaleId, 'aftersale_refund_dispatched', $operatorType, $operatorId, function ($order, $aftersale, &$afterCommit) use ($operatorType, $operatorId, $ip) {
            $aftersaleId = (int) $aftersale['id'];
            $status = (string) $aftersale['status'];
            $orderSn = (string) $order['order_sn'];
            if ((string) $order['mode'] === 'point' || !OrderPolicy::isRefundable($order['module'])) {
                return false;
            }
            $approved = round((float) $aftersale['approved_amount'], 2);
            $wholeOrder = (string) $aftersale['type'] === AftersaleType::CANCEL_ORDER;
            if ((!$wholeOrder && $approved <= 0) || ($wholeOrder && abs($approved - (float) $aftersale['apply_amount']) > self::AMOUNT_EPSILON)) {
                return false;
            }
            $toRefund = round($approved - $this->confirmedAmount($aftersale), 2);
            if ($toRefund > self::AMOUNT_EPSILON && DB::table('order_refund')->where('aftersale_id', $aftersaleId)->where('status', 'pending')->exists()) {
                return false;
            }
            if ($status !== AftersaleStatus::REFUNDING) {
                if (!in_array($status, array(AftersaleStatus::APPROVED, AftersaleStatus::RECEIVED, AftersaleStatus::REFUND_FAILED), true)
                    || (AftersaleType::requiresReturn($aftersale['type']) && $status === AftersaleStatus::APPROVED)) {
                    return false;
                }
                if (!$this->transition->changeStatus($aftersaleId, AftersaleStatus::REFUNDING, 'refund', $operatorType, $operatorId, $ip)
                    || ((string) $order['status'] !== OrderStatus::REFUNDING
                        && !$this->orderTransition->changeStatus($orderSn, OrderStatus::REFUNDING, $operatorType, $operatorId, $ip, 'aftersale_refund', $afterCommit))) {
                    throw new \RuntimeException('refund transition failed');
                }
                $aftersale['status'] = AftersaleStatus::REFUNDING;
                $order['status'] = OrderStatus::REFUNDING;
            }
            if ($toRefund > self::AMOUNT_EPSILON) {
                $res = $this->payment->refundOrder($orderSn, $toRefund, $aftersaleId, $operatorType, $operatorId);
                if ((float) $res['succeeded_amount'] + (float) $res['pending_amount'] + self::AMOUNT_EPSILON < $toRefund) {
                    throw new \RuntimeException('refund allocation incomplete');
                }
                // 历史售后可能有旧金额但缺少对应退款流水，本次新到账仍须计入。
                $aftersale['refunded_amount'] = round((float) $aftersale['refunded_amount'] + (float) $res['succeeded_amount'], 2);
            }
            return $this->settleLocked($order, $aftersale, $operatorType, $operatorId, $ip, $afterCommit);
        });
    }

    /**
     * 订单当前可退金额（委托 PaymentService，与退款派发同一口径）。
     *
     * @param int $orderId
     * @return float
     */
    public function availableRefundAmount($orderId)
    {
        return $this->payment->availableRefundAmount((int) $orderId);
    }

    /**
     * 审核售后申请，后台与工作台共用金额和状态校验。
     *
     * @param int $aftersaleId 售后单 ID
     * @param mixed $amount 审核金额
     * @param string $note 审核备注
     * @param string $operatorType 操作者类型
     * @param int $operatorId 操作者 ID
     * @param string $ip 操作 IP
     * @return string 错误语言键，成功时为空
     */
    public function approve($aftersaleId, $amount, $note, $operatorType, $operatorId, $ip)
    {
        $result = $this->withLockedAftersale($aftersaleId, 'aftersale_approved', $operatorType, $operatorId, function ($order, $aftersale) use ($amount, $note, $operatorType, $operatorId, $ip) {
            if ((string) $aftersale['status'] !== AftersaleStatus::PENDING) {
                return 'aftersale_handle_wrong';
            }
            if ((string) $order['mode'] === 'point' || !OrderPolicy::isRefundable($order['module'])) {
                return 'order_aftersale_not_supported';
            }
            $wholeOrder = (string) $aftersale['type'] === AftersaleType::CANCEL_ORDER;
            if ($wholeOrder && !$this->aftersaleService->requiresWholeOrderCancellation($order)) {
                return 'aftersale_handle_wrong';
            }
            $money = round((float) ($wholeOrder ? $aftersale['apply_amount'] : $amount), 2);
            if (!$wholeOrder && (!is_numeric($amount) || $money <= 0)) {
                return 'aftersale_money_invalid';
            }
            if ($money > $this->availableRefundAmount((int) $order['id']) + self::AMOUNT_EPSILON
                || $money > round((float) $aftersale['apply_amount'], 2) + self::AMOUNT_EPSILON) {
                return 'aftersale_money_over';
            }
            $aftersaleId = (int) $aftersale['id'];
            $data = array('approved_amount' => $money, 'handled_at' => date('Y-m-d H:i:s'));
            if ($operatorType === 'admin') {
                $data['admin_id'] = (int) $operatorId;
            }
            if (DB::table('aftersale')->where('id', $aftersaleId)->data($data)->update() === false
                || !$this->transition->changeStatus($aftersaleId, AftersaleStatus::APPROVED, 'approve', $operatorType, $operatorId, $ip, $note)) {
                throw new \RuntimeException('aftersale approval failed');
            }
            if (AftersaleType::requiresReturn($aftersale['type'])
                && !$this->transition->changeStatus($aftersaleId, AftersaleStatus::WAITING_RETURN, 'approve', $operatorType, $operatorId, $ip, $note)) {
                throw new \RuntimeException('aftersale return transition failed');
            }
            return '';
        });
        return $result === false ? 'aftersale_handle_wrong' : $result;
    }

    /**
     * 商家确认收到买家的退货。
     *
     * @param int $aftersaleId 售后单 ID
     * @param string $operatorType 操作者类型
     * @param int $operatorId 操作者 ID
     * @param string $ip 操作 IP
     * @return bool
     */
    public function receive($aftersaleId, $operatorType, $operatorId, $ip)
    {
        return $this->withLockedAftersale($aftersaleId, 'aftersale_received', $operatorType, $operatorId, function ($order, $aftersale) use ($operatorType, $operatorId, $ip) {
            return (string) $aftersale['status'] === AftersaleStatus::RETURN_SHIPPED
                && $this->transition->changeStatus((int) $aftersale['id'], AftersaleStatus::RECEIVED, 'receive', $operatorType, $operatorId, $ip);
        });
    }

    /**
     * 驳回或关闭售后，恢复订单的正常履约。
     *
     * @param int $aftersaleId 售后单 ID
     * @param string $note 驳回备注
     * @param string $operatorType 操作者类型
     * @param int $operatorId 操作者 ID
     * @param string $ip 操作 IP
     * @return bool
     */
    public function reject($aftersaleId, $note, $operatorType, $operatorId, $ip)
    {
        return $this->withLockedAftersale($aftersaleId, 'aftersale_rejected', $operatorType, $operatorId, function ($order, $aftersale, &$afterCommit) use ($note, $operatorType, $operatorId, $ip) {
            $aftersaleId = (int) $aftersale['id'];
            $status = (string) $aftersale['status'];
            if (!AftersaleStatus::canTransit($status, AftersaleStatus::REJECTED)) {
                return false;
            }
            if ($status === AftersaleStatus::REFUND_FAILED) {
                if ((string) $aftersale['type'] === AftersaleType::CANCEL_ORDER && $this->confirmedAmount($aftersale) > 0) {
                    return false;
                }
                $this->failPendingRefunds($aftersaleId, 'aftersale closed by merchant');
            }
            if (!$this->transition->changeStatus($aftersaleId, AftersaleStatus::REJECTED, 'reject', $operatorType, $operatorId, $ip, $note)) {
                throw new \RuntimeException('aftersale rejection failed');
            }
            $data = array('handled_at' => date('Y-m-d H:i:s'));
            if ($operatorType === 'admin') {
                $data['admin_id'] = (int) $operatorId;
            }
            DB::table('aftersale')->where('id', $aftersaleId)->data($data)->update();
            $orderId = (int) $order['id'];
            $hasOtherOpen = DB::table('aftersale')->where('order_id', $orderId)->where('status', 'NOT IN', AftersaleStatus::terminal())->exists();
            if (!$hasOtherOpen) {
                if (!$this->restoreOrderAfterRefundClosed($aftersaleId, $operatorType, $operatorId, $ip, $afterCommit)) {
                    throw new \RuntimeException('order refund closure failed');
                }
                DB::table('order')->where('id', $orderId)->data(array('aftersale_status' => 0))->update();
                $this->aftersaleService->restoreAftersaleEligibility($orderId);
            }
            return true;
        });
    }

    /**
     * 买家提交寄回信息，运单与售后状态一起保存。
     *
     * @param int $aftersaleId 售后单 ID
     * @param int $userId 买家 ID
     * @param string $company 物流公司
     * @param string $trackingNo 运单号
     * @param string $ip 操作 IP
     * @return bool
     */
    public function returnShipping($aftersaleId, $userId, $company, $trackingNo, $ip)
    {
        return $this->withLockedAftersale($aftersaleId, 'aftersale_return_shipped', 'user', $userId, function ($order, $aftersale) use ($userId, $company, $trackingNo, $ip) {
            if ((int) $aftersale['user_id'] !== (int) $userId || (string) $aftersale['status'] !== AftersaleStatus::WAITING_RETURN) {
                return false;
            }
            $id = (int) $aftersale['id'];
            $data = array('shipping_company' => $company, 'tracking_no' => $trackingNo, 'shipped_at' => date('Y-m-d H:i:s'));
            $exists = DB::table('aftersale_return')->where('aftersale_id', $id)->exists();
            $saved = $exists ? DB::table('aftersale_return')->where('aftersale_id', $id)->data($data)->update() !== false
                : (bool) DB::table('aftersale_return')->data($data + array('aftersale_id' => $id))->insert();
            if (!$saved || !$this->transition->changeStatus($id, AftersaleStatus::RETURN_SHIPPED, 'ship', 'user', $userId, $ip)) {
                throw new \RuntimeException('aftersale return shipping failed');
            }
            return true;
        });
    }

    /**
     * 买家撤销申请，或撤销逾期未寄回的售后。
     *
     * @param int $aftersaleId 售后单 ID
     * @param string $operatorType 操作者类型
     * @param int $operatorId 操作者 ID
     * @param string $ip 操作 IP
     * @return bool
     */
    public function cancel($aftersaleId, $operatorType, $operatorId, $ip)
    {
        return $this->withLockedAftersale($aftersaleId, 'aftersale_cancelled', $operatorType, $operatorId, function ($order, $aftersale) use ($operatorType, $operatorId, $ip) {
            $status = (string) $aftersale['status'];
            if ($operatorType === 'system') {
                if ($status !== AftersaleStatus::WAITING_RETURN || empty($aftersale['expired_at'])
                    || (string) $aftersale['expired_at'] > date('Y-m-d H:i:s')) {
                    return false;
                }
            } elseif ((int) $aftersale['user_id'] !== (int) $operatorId || !AftersaleStatus::canTransit($status, AftersaleStatus::CANCELLED)) {
                return false;
            }
            $note = $operatorType === 'system' ? '买家逾期未寄回，系统自动撤销' : '';
            if (!$this->transition->changeStatus((int) $aftersale['id'], AftersaleStatus::CANCELLED, 'cancel', $operatorType, $operatorId, $ip, $note)) {
                return false;
            }
            $orderId = (int) $order['id'];
            DB::table('order')->where('id', $orderId)->data(array('aftersale_status' => 0))->update();
            $this->aftersaleService->restoreAftersaleEligibility($orderId);
            return true;
        });
    }

    /**
     * 退款收尾：据 aftersale.refunded_amount 判断是否全额退完，全额则推进售后 REFUNDED + 订单退款终态。
     *
     * 供 dispatch 末尾调用，也供管理员收尾网关 pending 退款（markRefundSucceeded 后）再调用一次。
     *
     * @param int $aftersaleId
     * @param string $operatorType
     * @param int $operatorId
     * @param string $ip
     * @return bool
     */
    public function settle($aftersaleId, $operatorType = 'system', $operatorId = 0, $ip = '')
    {
        return $this->withLockedAftersale($aftersaleId, 'aftersale_refund_settled', $operatorType, $operatorId, function ($order, $aftersale, &$afterCommit) use ($operatorType, $operatorId, $ip) {
            return $this->settleLocked($order, $aftersale, $operatorType, $operatorId, $ip, $afterCommit);
        });
    }

    /**
     * 在订单与售后行锁内同步到账金额及退款终态。
     *
     * @param array $order 订单
     * @param array $aftersale 售后单
     * @param string $operatorType 操作者类型
     * @param int $operatorId 操作者 ID
     * @param string $ip 操作 IP
     * @param array $afterCommit 提交后联动
     * @return bool
     */
    private function settleLocked(array $order, array $aftersale, $operatorType, $operatorId, $ip, array &$afterCommit)
    {
        $aftersaleId = (int) $aftersale['id'];
        $approved = round((float) $aftersale['approved_amount'], 2);
        $refunded = $this->confirmedAmount($aftersale);
        if (DB::table('aftersale')->where('id', $aftersaleId)->data(array('refunded_amount' => $refunded))->update() === false) {
            throw new \RuntimeException('aftersale refund total update failed');
        }
        $wholeOrder = (string) $aftersale['type'] === AftersaleType::CANCEL_ORDER;
        if ((!$wholeOrder && $approved <= 0) || $refunded + self::AMOUNT_EPSILON < $approved) {
            return true;
        }
        if ((string) $aftersale['status'] !== AftersaleStatus::REFUNDED) {
            if (!$this->transition->changeStatus($aftersaleId, AftersaleStatus::REFUNDED, 'refund', $operatorType, $operatorId, $ip)) {
                throw new \RuntimeException('aftersale refund completion failed');
            }
            $this->aftersaleService->finalizeRefundedOrderSideEffects($aftersaleId);
        }
        return $this->finalizeOrderRefundStatus($order, $operatorType, $operatorId, $ip, $afterCommit, $wholeOrder);
    }

    /**
     * 汇总成功退款流水，保留历史售后已经确认的金额。
     *
     * @param array $aftersale 售后单
     * @return float
     */
    private function confirmedAmount(array $aftersale)
    {
        $ledger = (float) DB::table('order_refund')->where('aftersale_id', (int) $aftersale['id'])
            ->where('status', 'succeeded')->sum('amount');
        return round(max($ledger, (float) $aftersale['refunded_amount']), 2);
    }

    /**
     * 按统一锁顺序执行售后操作，提交后再发订单联动。
     *
     * @param int $aftersaleId 售后单 ID
     * @param callable $callback 持锁操作
     * @return mixed 操作结果
     */
    private function withLockedAftersale($aftersaleId, $event, $operatorType, $operatorId, callable $callback)
    {
        $orderId = (int) DB::table('aftersale')->where('id', (int) $aftersaleId)->value('order_id');
        if (!$orderId) {
            return false;
        }
        $afterCommit = array();
        $context = array('order_id' => $orderId, 'aftersale_id' => (int) $aftersaleId,
            'operator_type' => $operatorType, 'operator_id' => (int) $operatorId);
        try {
            $result = DB::transaction(function () use ($aftersaleId, $orderId, $callback, &$afterCommit, &$context) {
                $order = DB::table('order')->where('id', $orderId)->lock('FOR UPDATE')->find();
                $aftersale = DB::table('aftersale')->where('id', (int) $aftersaleId)->lock('FOR UPDATE')->find();
                if (!$order || !$aftersale) {
                    return false;
                }
                $context['order_sn'] = (string) $order['order_sn'];
                $context['aftersale_sn'] = (string) $aftersale['aftersale_sn'];
                return $callback($order, $aftersale, $afterCommit);
            });
        } catch (\Exception $e) {
            Log::orderEvent('aftersale_transaction_failed', $context + array('stage' => $event), 'error');
            return false;
        }
        foreach ($afterCommit as $effect) {
            $effect();
        }
        if ($result === true || $result === '') {
            Log::orderEvent($event, $context);
        }
        return $result;
    }

    /**
     * 网关退款超时转人工时，释放该售后单下 pending 退款占用，允许后续重试重新申请。
     *
     * @param int $aftersaleId
     * @param string $reason
     * @return void
     */
    private function failPendingRefunds($aftersaleId, $reason = '')
    {
        $aftersaleId = (int) $aftersaleId;
        if ($aftersaleId <= 0) {
            return;
        }

        $rows = DB::table('order_refund')
            ->where('aftersale_id', $aftersaleId)
            ->where('status', 'pending')
            ->select();
        foreach ((array) $rows as $row) {
            if (!$this->payment->markRefundFailed((string) $row['refund_sn'], $reason)) {
                throw new \RuntimeException('refund failure status write failed');
            }
        }
    }

    /**
     * 核实网关未到账后标记退款失败，释放占用金额。
     *
     * @param int $aftersaleId 售后单 ID
     * @param string $operatorType 操作者类型
     * @param int $operatorId 操作者 ID
     * @param string $ip 操作 IP
     * @return bool
     */
    public function failGatewayRefund($aftersaleId, $operatorType, $operatorId, $ip)
    {
        return $this->withLockedAftersale($aftersaleId, 'aftersale_gateway_refund_failed', $operatorType, $operatorId, function ($order, $aftersale) use ($operatorType, $operatorId, $ip) {
            $status = (string) $aftersale['status'];
            $aftersaleId = (int) $aftersale['id'];
            if (!in_array($status, array(AftersaleStatus::REFUNDING, AftersaleStatus::REFUND_FAILED), true)) {
                return false;
            }
            $this->failPendingRefunds($aftersaleId, 'manual by ' . $operatorType);
            if ($status === AftersaleStatus::REFUNDING
                && !$this->transition->changeStatus($aftersaleId, AftersaleStatus::REFUND_FAILED, 'refund', $operatorType, $operatorId, $ip)) {
                throw new \RuntimeException('aftersale refund failure transition failed');
            }
            $this->transition->writeLog($aftersaleId, 'refund_fail_mark', $operatorType, $operatorId, '商家标记网关退款失败', $ip);
            return true;
        });
    }

    /**
     * 退款超时转人工，保留网关退款待核实的金额占用。
     *
     * @param int $aftersaleId 售后单 ID
     * @return bool
     */
    public function timeoutRefund($aftersaleId)
    {
        return $this->withLockedAftersale($aftersaleId, 'aftersale_refund_timed_out', 'system', 0, function ($order, $aftersale) {
            return (string) $aftersale['status'] === AftersaleStatus::REFUNDING
                && !empty($aftersale['expired_at']) && (string) $aftersale['expired_at'] <= date('Y-m-d H:i:s')
                && $this->transition->changeStatus((int) $aftersale['id'], AftersaleStatus::REFUND_FAILED, 'refund', 'system', 0, '', '退款超时，转人工核实');
        });
    }

    /**
     * 退款失败后管理员关闭售后时，把订单从「退款中」恢复到退款前状态。
     *
     * 回退口径：
     * - 该订单仍有其他未结售后时保持 REFUNDING，避免提前解除退款占位；
     * - 已发生部分退款（钱包腿已到账）时保留 PARTIAL_REFUNDED，不抹掉已退金额；
     * - 无实际退款时优先按状态日志还原退款前状态，日志缺失再按完成时间推断。
     *
     * @param int $aftersaleId 即将被关闭的售后单
     * @param string $operatorType
     * @param int $operatorId
     * @param string $ip
     * @return bool true=已恢复或无需恢复；false=售后/订单不存在或状态迁移失败
     */
    private function restoreOrderAfterRefundClosed($aftersaleId, $operatorType, $operatorId, $ip, array &$afterCommit)
    {
        $aftersaleId = (int) $aftersaleId;
        $aftersale = DB::table('aftersale')->where('id', $aftersaleId)->find();
        if (!$aftersale) {
            return false;
        }
        $order = DB::table('order')->where('id', (int) $aftersale['order_id'])->find();
        if (!$order) {
            return false;
        }
        if ((string) $order['status'] !== OrderStatus::REFUNDING) {
            return true;
        }

        // 同一订单还有其他未结售后（含另一笔退款失败）时保持退款中，等其处理完再收尾
        $hasOtherOpen = DB::table('aftersale')
            ->where('order_id', (int) $order['id'])
            ->where('id', '<>', $aftersaleId)
            ->where('status', 'NOT IN', AftersaleStatus::terminal())
            ->exists();
        if ($hasOtherOpen) {
            return true;
        }

        $refunded = round((float) $aftersale['refunded_amount'], 2);
        if ($refunded > 0) {
            $target = OrderStatus::PARTIAL_REFUNDED;
        } else {
            // 退款前状态优先取状态日志（可一次性还原 PARTIAL_REFUNDED 等历史），缺失时按完成时间推断
            $restoreFrom = (string) DB::table('order_status_log')
                ->where('order_id', (int) $order['id'])
                ->where('to_status', OrderStatus::REFUNDING)
                ->where('from_status', '<>', OrderStatus::REFUNDING)
                ->order('id DESC')
                ->value('from_status');
            $target = in_array($restoreFrom, array(OrderStatus::PAID, OrderStatus::COMPLETED, OrderStatus::PARTIAL_REFUNDED), true)
                ? $restoreFrom
                : (!empty($order['completed_at']) ? OrderStatus::COMPLETED : OrderStatus::PAID);
        }

        if (!$this->orderTransition->changeStatus((string) $order['order_sn'], $target, $operatorType, $operatorId, $ip, 'aftersale_refund_closed', $afterCommit)) {
            return false;
        }
        if ($target === OrderStatus::PARTIAL_REFUNDED) {
            DB::table('order')->where('id', (int) $order['id'])->data(array('refund_status' => $target))->update();
        }

        return true;
    }

    /**
     * 收尾一笔 pending 网关退款：管理员在网关后台完成退款后回填。
     *
     * 流程：标记 dou_order_refund 该笔 succeeded（{@see PaymentService::markRefundSucceeded}），
     * 把到账金额累加进 aftersale.refunded_amount，再调 {@see settle} 判定售后 / 订单是否退款终态。
     *
     * @param string $refundSn 待确认的退款单号
     * @param string $operatorType
     * @param int $operatorId
     * @param string $ip
     * @return bool true=收尾成功；false=退款单不存在 / 非 pending / 金额为 0
     */
    public function confirmGatewayRefund($refundSn, $operatorType = 'admin', $operatorId = 0, $ip = '')
    {
        $refundSn = (string) $refundSn;
        $refund = DB::table('order_refund')->where('refund_sn', $refundSn)->find();
        if (!$refund || !in_array((string) $refund['status'], array('pending', 'succeeded'), true)) {
            return false;
        }
        $aftersaleId = (int) $refund['aftersale_id'];

        if ($aftersaleId <= 0) {
            return (string) $refund['status'] === 'succeeded' || $this->payment->markRefundSucceeded($refundSn) > 0;
        }
        return $this->withLockedAftersale($aftersaleId, 'aftersale_gateway_refund_confirmed', $operatorType, $operatorId, function ($order, $aftersale, &$afterCommit) use ($refundSn, $operatorType, $operatorId, $ip) {
            $status = (string) DB::table('order_refund')->where('refund_sn', $refundSn)->value('status');
            if ($status === 'pending') {
                $previous = $this->confirmedAmount($aftersale);
                $amount = $this->payment->markRefundSucceeded($refundSn);
                if ($amount <= 0) {
                    return false;
                }
                $aftersale['refunded_amount'] = round($previous + $amount, 2);
                $this->transition->writeLog((int) $aftersale['id'], 'refund', $operatorType, $operatorId, '确认网关退款 ' . $refundSn, $ip);
            } elseif ($status !== 'succeeded') {
                return false;
            }
            return $this->settleLocked($order, $aftersale, $operatorType, $operatorId, $ip, $afterCommit);
        });
    }

    /**
     * 据「售后已退合计 vs 券后商品净额」推进订单退款终态（REFUNDED / PARTIAL_REFUNDED）。
     *
     * 只统计售后关联退款（aftersale_id>0），排除 overpay / late_payment / cancel 等非售后资金流；
     * 比较目标为「券后商品净额」，不含运费；目标为 0（100% 优惠等）时改用数量覆盖判定。
     *
     * @param array|false $order
     * @param string $operatorType
     * @param int $operatorId
     * @param string $ip
     * @param array $afterCommit 提交后联动
     * @param bool $wholeOrder 是否整单取消
     * @return bool
     */
    private function finalizeOrderRefundStatus($order, $operatorType, $operatorId, $ip, array &$afterCommit, $wholeOrder)
    {
        if ($order) {
            $orderId = (int) $order['id'];
            $orderSn = (string) $order['order_sn'];
            $orderRefunded = round((float) DB::table('order_refund')
                ->where('order_id', $orderId)
                ->where('aftersale_id', '>', 0)
                ->where('status', 'succeeded')
                ->sum('amount'), 2);

            // 比较目标：券后商品净额（不含运费），一律取订单币快照列；为 0 时走数量覆盖判定
            $itemTarget = isset($order['currency_item_amount']) ? round((float) $order['currency_item_amount'], 2) : 0.0;

            if ($wholeOrder) {
                $target = OrderStatus::REFUNDED;
            } elseif ($itemTarget > 0) {
                $target = ($orderRefunded + self::AMOUNT_EPSILON >= $itemTarget)
                    ? OrderStatus::REFUNDED
                    : OrderStatus::PARTIAL_REFUNDED;
            } else {
                // 目标为 0：以「售后已退数量是否覆盖全部下单数量」判定
                $orderedQty = (int) DB::table('order_item')->where('order_id', $orderId)->sum('item_number');
                $refundedIds = array();
                foreach ((array) DB::table('aftersale')->where('order_id', $orderId)->where('status', AftersaleStatus::REFUNDED)->select() as $aftersaleRow) {
                    $refundedIds[] = (int) $aftersaleRow['id'];
                }
                $refundedQty = 0;
                if (!empty($refundedIds)) {
                    $refundedQty = (int) DB::table('aftersale_item')->whereIn('aftersale_id', $refundedIds)->sum('quantity');
                }
                $target = ($orderedQty > 0 && $refundedQty >= $orderedQty)
                    ? OrderStatus::REFUNDED
                    : OrderStatus::PARTIAL_REFUNDED;
            }

            if ((string) $order['status'] === OrderStatus::REFUNDING
                && !$this->orderTransition->changeStatus($orderSn, $target, $operatorType, $operatorId, $ip, 'aftersale_refund', $afterCommit)) {
                throw new \RuntimeException('order refund completion failed');
            }
            if (DB::table('order')->where('id', $orderId)->data(array('refund_status' => $target))->update() === false) {
                throw new \RuntimeException('order refund status write failed');
            }
        }
        return true;
    }
}
