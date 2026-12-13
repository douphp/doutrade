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
use Dou\Core\Infra\Log\Log;
use Dou\Core\Service\BaseService;
use Dou\Core\Service\Payment\PaymentService;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 统一取消订单：状态机 + 关闭 pending 支付 + 退回钱包腿。
 *
 * 前端 / 工作台 / 后台批量 / 自动取消共用，避免各路径各写一份直接 UPDATE 导致：
 * 状态无守卫、库存锁未释放、优惠券未退回、钱包退款遗漏、关联套餐表 SQL 报错。
 */
class OrderCancellation extends BaseService
{
    /** @var OrderStatusTransition */
    private $transition;

    /** @var PaymentService */
    private $paymentService;

    /**
     * @param OrderStatusTransition $transition
     * @param PaymentService $paymentService
     */
    public function __construct(OrderStatusTransition $transition, PaymentService $paymentService)
    {
        $this->transition = $transition;
        $this->paymentService = $paymentService;
    }

    /**
     * 取消订单。
     *
     * @param string $orderSn
     * @param string $reason
     * @param string $operatorType system/user/admin/work
     * @param int $operatorId
     * @param string $ip
     * @param array $allowedStatuses 允许取消的源状态
     * @param bool $returnedCod 已发货的货到付款订单是否已确认拒收退回
     * @return bool
     */
    public function cancel($orderSn, $reason = '', $operatorType = 'system', $operatorId = 0, $ip = '', array $allowedStatuses = array(OrderStatus::PENDING), $returnedCod = false)
    {
        $orderSn = (string) $orderSn;
        if ($orderSn === '') {
            return false;
        }

        $effects = array();
        try {
            $cancelled = DB::transaction(function () use ($orderSn, $reason, $operatorType, $operatorId, $ip, $allowedStatuses, $returnedCod, &$effects) {
                $order = DB::table('order')->where('order_sn', $orderSn)->lock('FOR UPDATE')->find();
                if (!$order || !in_array((string) $order['status'], $allowedStatuses, true)) {
                    return false;
                }
                $cod = (string) $order['status'] === OrderStatus::AWAITING_CONFIRMATION && $order['pay_id'] === 'cod';
                if (($returnedCod && (!$cod || empty($order['shipped_at'])))
                    || (!$returnedCod && !empty($order['shipped_at']))
                    || ($operatorType !== 'admin' && $order['status'] !== OrderStatus::PENDING && !$cod)
                    || (currency()->orderAmount($order) > 0 && $this->paymentService->remainingAmount($order, true) <= 0)) {
                    return false;
                }
                if (!$this->transition->changeStatus($orderSn, OrderStatus::CANCELLED, $operatorType, $operatorId, $ip,
                    $reason, $effects, $allowedStatuses)) {
                    return false;
                }
                $this->paymentService->closePendingForOrder($orderSn, $reason !== '' ? $reason : 'order cancelled');
                $this->paymentService->refundCapturedLegsOnCancel($orderSn, $reason);
                $this->paymentService->refundWalletPaymentOnCancel($orderSn);
                return true;
            });
        } catch (\Exception $e) {
            Log::orderEvent('order_cancel_failed', array('order_sn' => $orderSn, 'operator_type' => $operatorType,
                'operator_id' => (int) $operatorId), Log::ERROR);
            return false;
        }

        if ($cancelled) {
            foreach ($effects as $effect) {
                $effect();
            }
            Log::orderEvent('order_cancelled', array('order_sn' => $orderSn, 'operator_type' => $operatorType,
                'operator_id' => (int) $operatorId));
        }
        return $cancelled;
    }
}
