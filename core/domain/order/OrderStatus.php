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

namespace Dou\Core\Domain\Order;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 订单状态枚举与表驱动迁移校验。
 *
 * 主流框架风格的字符串状态枚举，配合 dou_order.status / dou_order_item.order_status (varchar)。
 *
 * 状态语义：
 * - PENDING               下单成功，等待付款
 * - AWAITING_CONFIRMATION 离线付款已上传凭证，等待管理员审核
 * - PAID                  已付款
 * - COMPLETED             已完成（无物流业务从 PAID 直接跨到 COMPLETED；
 *                         有物流业务在发货完成后到 COMPLETED）
 * - CANCELLED             已取消（含自动取消未付款超时订单）
 * - REFUNDING             退款中（售后审核通过后进入，等待退款落定）
 * - REFUNDED             已全额退款（终态）
 * - PARTIAL_REFUNDED      已部分退款（仍可继续退至全额 → REFUNDING）
 */
class OrderStatus
{
    const PENDING = 'pending';
    const AWAITING_CONFIRMATION = 'awaiting_confirmation';
    const PAID = 'paid';
    const COMPLETED = 'completed';
    const CANCELLED = 'cancelled';
    const REFUNDING = 'refunding';
    const REFUNDED = 'refunded';
    const PARTIAL_REFUNDED = 'partial_refunded';

    /**
     * 判断是否已选择货到付款，尚未确认实收。
     *
     * @param array $order 订单快照
     * @return bool
     */
    public static function awaitsCodReceipt(array $order)
    {
        return isset($order['status'], $order['pay_id'])
            && (string) $order['status'] === self::AWAITING_CONFIRMATION && (string) $order['pay_id'] === 'cod';
    }

    /**
     * 判断用户或工作台能否直接取消该订单。
     *
     * @param array $order 订单快照
     * @return bool
     */
    public static function canCancelUnshipped(array $order)
    {
        return empty($order['shipped_at']) && ($order['status'] === self::PENDING || self::awaitsCodReceipt($order));
    }

    /**
     * 合法状态迁移表。
     *
     * 键 = from，值 = 允许的 to 列表。
     * 离线付款审核驳回时 AWAITING_CONFIRMATION → PENDING，允许用户重新发起支付。
     * 退款链：PAID / COMPLETED 在售后周期内可进 REFUNDING；退款失败后驳回关闭时，
     * 订单按退款前状态回退到 PAID / COMPLETED；退款落定到 REFUNDED（全额，终态）
     * 或 PARTIAL_REFUNDED（部分，可继续退）。
     *
     * @var array
     */
    private static $transitions = array(
        self::PENDING => array(self::AWAITING_CONFIRMATION, self::PAID, self::CANCELLED),
        self::AWAITING_CONFIRMATION => array(self::PAID, self::PENDING, self::CANCELLED),
        self::PAID => array(self::COMPLETED, self::REFUNDING),
        self::COMPLETED => array(self::REFUNDING),
        self::REFUNDING => array(self::REFUNDED, self::PARTIAL_REFUNDED, self::PAID, self::COMPLETED),
        self::PARTIAL_REFUNDED => array(self::REFUNDING),
        self::REFUNDED => array(),
        self::CANCELLED => array(),
    );

    /**
     * 校验状态迁移是否合法。
     *
     * @param string $from
     * @param string $to
     * @return bool
     */
    public static function canTransit($from, $to)
    {
        $from = (string) $from;
        $to = (string) $to;
        if (!isset(self::$transitions[$from])) {
            return false;
        }
        return in_array($to, self::$transitions[$from], true);
    }

    /**
     * 全部状态值列表。
     *
     * @return array
     */
    public static function all()
    {
        return array(
            self::PENDING,
            self::AWAITING_CONFIRMATION,
            self::PAID,
            self::COMPLETED,
            self::CANCELLED,
            self::REFUNDING,
            self::REFUNDED,
            self::PARTIAL_REFUNDED,
        );
    }

    /**
     * 判断给定值是否为合法订单状态。
     *
     * @param mixed $status
     * @return bool
     */
    public static function isValid($status)
    {
        return in_array((string) $status, self::all(), true);
    }

    /**
     * 状态徽章语义配色：终态成功→success；待处理/进行中→warning；取消→danger；信息态→info。
     *
     * @param mixed $status
     * @return string success|warning|danger|info
     */
    public static function badgeClass($status)
    {
        $status = (string) $status;
        if ($status === self::COMPLETED) {
            return 'success';
        }
        if ($status === self::CANCELLED) {
            return 'danger';
        }
        if ($status === self::PAID || $status === self::REFUNDED || $status === self::PARTIAL_REFUNDED) {
            return 'info';
        }
        return 'warning';
    }
}
