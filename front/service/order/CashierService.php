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

namespace Dou\Front\Service\Order;

use Dou\Core\Domain\Order\OrderPolicy;
use Dou\Core\Domain\Order\OrderStatus;
use Dou\Core\Domain\Payment\PaymentStatus;
use Dou\Core\Facade\DB;
use Dou\Core\Infra\Log\Log;
use Dou\Core\Service\BaseService;
use Dou\Core\Service\Order\OrderCheckoutOptions;
use Dou\Core\Service\Order\OrderService as OrderCore;
use Dou\Core\Service\Order\OrderStatusTransition;
use Dou\Core\Service\Payment\PaymentService;
use Dou\Core\Support\Util;
use Dou\Front\Model\Order\Order;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 前台收银台业务层（收银台 / 支付页 / 线下凭证 / 货到付款）。
 *
 * 控制器仅负责参数收集与响应格式化，支付台账与状态推进在此类完成。
 */
class CashierService extends BaseService
{
    /** @var OrderCore */
    private $order;

    /** @var PaymentService */
    private $paymentService;

    /** @var OrderStatusTransition */
    private $orderStatusTransition;

    /**
         * @param OrderCore $order
         * @param PaymentService $paymentService 支付台账服务（dou_order_payment）
         * @param OrderStatusTransition $orderStatusTransition 订单状态机
         */
    public function __construct(
        OrderCore $order,
        PaymentService $paymentService,
        OrderStatusTransition $orderStatusTransition
    ) {
        $this->order = $order;
        $this->paymentService = $paymentService;
        $this->orderStatusTransition = $orderStatusTransition;
    }

    /**
     * 获取收银台订单
     *
     * @param int $userId
     * @param string $orderSn
     * @return array|null
     */
    public function getCashierOrder($userId, $orderSn)
    {
        $orderModel = Order::where('order_sn', $orderSn)
            ->where('status', OrderStatus::PENDING)
            ->where('user_id', $userId)
            ->first();
        $order = $orderModel ? $orderModel->getAttributes() : null;
        if (!$order) {
            return null;
        }

        $order['order_id'] = (int) $order['id'];
        $order = $this->decorateCurrency($order);
        $order['pay_time_limit'] = $this->order->payTimeLimit($order['created_at'], true);

        return $order;
    }

    /**
     * 获取支付页订单
     *
     * @param int $userId
     * @param string $orderSn
     * @return array|null
     */
    public function getPayOrder($userId, $orderSn)
    {
        $orderModel = Order::where('order_sn', $orderSn)
            ->where('status', OrderStatus::PENDING)
            ->where('user_id', $userId)
            ->first();
        $order = $orderModel ? $orderModel->getAttributes() : null;
        if (!$order || !$this->canStartPayment($order)) {
            return null;
        }

        $order['order_id'] = (int) $order['id'];
        $order = $this->decorateCurrency($order);
        $order['pay_time_limit'] = $this->order->payTimeLimit($order['created_at'], true);

        return $order;
    }

    /**
     * 判断订单是否仍处于允许发起付款的期限。
     *
     * @param array $order 订单快照
     * @return bool
     */
    private function canStartPayment(array $order)
    {
        return time() < OrderCheckoutOptions::payDeadline($order['created_at']);
    }

    /**
     * 按订单币快照装饰订单：格式化应付并附带币种上下文。
     *
     * @param array $order
     * @return array
     */
    private function decorateCurrency(array $order)
    {
        $ctx = currency()->contextForOrder($order);
        $order['currency_code'] = $ctx['code'];
        $order['currency_rate'] = $ctx['rate'];
        $order['currency_decimal'] = $ctx['decimals'];
        $order['currency_symbol'] = $ctx['symbol'];
        $order['order_amount_format'] = Util::formatCurrency(currency()->orderAmount($order), $ctx);

        return $order;
    }

    /** 根据订单与成功支付台账计算剩余应付，购物订单不抵扣储值余额。 */
    public function remainingAmount(array $order)
    {
        return $this->paymentService->remainingAmount($order);
    }

    /** 上传付款凭证前校验订单和线下支付记录，不执行任何余额扣款。 */
    public function assertPaymentReady($userId, $orderSn, $paymentSn = '')
    {
        $order = DB::table('order')->where('order_sn', (string) $orderSn)
            ->where('user_id', (int) $userId)->where('status', OrderStatus::PENDING)->find();
        $payment = $this->paymentService->findBySn((string) $paymentSn);
        $ok = $order && $this->canStartPayment($order) && $payment && (int) $payment['order_id'] === (int) $order['id']
            && (string) $payment['gateway'] === 'offlinepay'
            && (string) $payment['status'] === PaymentStatus::PENDING;
        return array('ok' => (bool) $ok, 'msg' => $ok ? '' : lang('order_payment_invalid', lang('illegal')));
    }

    /**
     * 保存线下付款凭证
     *
     * 把上传后的凭证路径挂到对应 dou_order_payment 行（payment_sn 来自 offlinepay
     * 渲染的上传表单），并把订单状态推进到 awaiting_confirmation 等待管理员确认。
     * payment 自身仍保持 pending，由后台 payCheck / payReject 推进到终态。
     *
     * @param int $userId
     * @param string $orderSn
     * @param string $paymentSn 上传表单内嵌的 payment_sn
     * @param string $payEvidencePath attachment()->store 返回的文件路径
     * @return bool
     */
    public function savePayEvidence($userId, $orderSn, $paymentSn, $payEvidencePath)
    {
        if ((string) $payEvidencePath === '') {
            return false;
        }
        return $this->reserveManualPayment($userId, $orderSn, $paymentSn, 'offlinepay', $payEvidencePath);
    }

    /**
     * 选择货到付款，实际收款由后台在发货后确认。
     *
     * @param int $userId 会员 ID
     * @param string $orderSn 订单号
     * @param string $paymentSn 支付流水号
     * @return bool
     */
    public function submitCod($userId, $orderSn, $paymentSn)
    {
        return $this->order->getShippingList()
            && $this->reserveManualPayment($userId, $orderSn, $paymentSn, 'cod');
    }

    /**
     * 提交线下凭证或确认货到付款方式。
     *
     * @param int $userId 会员 ID
     * @param string $orderSn 订单号
     * @param string $paymentSn 支付流水号
     * @param string $gateway 付款方式
     * @param string $evidence 凭证路径
     * @return bool
     */
    private function reserveManualPayment($userId, $orderSn, $paymentSn, $gateway, $evidence = '')
    {
        if ((string) $paymentSn === '') {
            return false;
        }
        $event = $gateway === 'cod' ? 'cod_selected' : 'offline_evidence_submitted';
        try {
            $saved = DB::transaction(function () use ($userId, $orderSn, $paymentSn, $gateway, $evidence, $event) {
                $order = DB::table('order')->where('order_sn', $orderSn)->where('user_id', (int) $userId)
                    ->lock('FOR UPDATE')->find();
                if (!$order || (string) $order['status'] !== OrderStatus::PENDING || !$this->canStartPayment($order)
                    || ($gateway === 'cod' && !OrderPolicy::canUseCod($order['module']))) {
                    return false;
                }
                $payment = DB::table('order_payment')->where('order_id', (int) $order['id'])
                    ->where('payment_sn', (string) $paymentSn)->where('gateway', $gateway)
                    ->where('status', PaymentStatus::PENDING)->lock('FOR UPDATE')->find();
                $remaining = $this->paymentService->remainingAmount($order, true);
                if (!$payment || $remaining <= 0 || abs((float) $payment['amount'] - $remaining) >= 0.005
                    || ($gateway === 'cod' && abs(currency()->orderAmount($order) - $remaining) >= 0.005)) {
                    return false;
                }
                $data = $gateway === 'cod' ? array('expired_at' => null) : array('pay_evidence' => (string) $evidence);
                $effects = array();
                if (DB::table('order_payment')->where('id', (int) $payment['id'])->data($data)->update() === false
                    || !$this->orderStatusTransition->changeStatus($orderSn, OrderStatus::AWAITING_CONFIRMATION,
                        'user', (int) $userId, '', $event, $effects, array(OrderStatus::PENDING))
                    || DB::table('order')->where('id', (int) $order['id'])->data(array('pay_id' => $gateway))->update() === false) {
                    throw new \RuntimeException('manual payment update failed');
                }
                return true;
            });
        } catch (\Exception $e) {
            Log::orderEvent('manual_payment_update_failed', array('order_sn' => $orderSn, 'payment_sn' => $paymentSn,
                'gateway' => $gateway), Log::ERROR);
            return false;
        }

        if ($saved) {
            Log::orderEvent($event, array('order_sn' => $orderSn, 'payment_sn' => $paymentSn,
                'operator_type' => 'user', 'operator_id' => (int) $userId));
        }
        return $saved;
    }

    /**
     * 查找订单待人工确认的付款。
     *
     * @param int $orderId 订单 ID
     * @param string $gateway 付款方式
     * @return array|null
     */
    public function pendingManualPayment($orderId, $gateway)
    {
        $order = DB::table('order')->where('id', (int) $orderId)
            ->where('status', OrderStatus::AWAITING_CONFIRMATION)->where('pay_id', $gateway)->find();
        if (!$order || ($gateway === 'cod' && empty($order['shipped_at']))) {
            return null;
        }
        $query = DB::table('order_payment')->where('order_id', (int) $orderId)
            ->where('gateway', $gateway)->where('status', PaymentStatus::PENDING);
        if ($gateway === 'offlinepay') {
            $query->where('pay_evidence', '<>', '');
        } elseif ($gateway !== 'cod') {
            return null;
        }
        $payment = $query->order('id DESC')->find();
        return $payment ?: null;
    }

    /**
     * 由已授权操作员确认线下或货到付款的实际到账。
     *
     * @param int $orderId 订单 ID
     * @param string $gateway 付款方式
     * @param string $operatorType 操作者类型
     * @param int $operatorId 操作者 ID
     * @return bool
     */
    public function confirmManualPayment($orderId, $gateway, $operatorType, $operatorId)
    {
        $payment = $this->pendingManualPayment($orderId, $gateway);
        return $payment && $this->paymentService->markSucceeded((string) $payment['payment_sn'], '', '', null, '',
            $operatorType, (int) $operatorId, $gateway === 'cod' ? 'cod_received' : 'offline_payment_confirmed');
    }
}
