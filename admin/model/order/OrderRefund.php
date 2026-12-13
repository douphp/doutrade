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

namespace Dou\Admin\Model\Order;

use Dou\Core\Orm\Builder;
use Dou\Core\Orm\Model;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 订单退款单（order_refund）后台模型。
 *
 * 每笔退款一行，按 order_payment_id 指向原始支付（混合支付下网关/余额分别退款各成一行）。
 */
class OrderRefund extends Model
{
    protected $table = 'order_refund';
    protected $primary = 'id';

    /** @var array */
    protected $casts = array(
        'id' => 'int',
        'order_id' => 'int',
        'aftersale_id' => 'int',
        'order_payment_id' => 'int',
        'refunded_at' => 'datetime:Y-m-d H:i:s',
        'created_at' => 'datetime:Y-m-d H:i:s',
    );

    /**
     * 按订单筛选；$orderId <= 0 透传。
     *
     * @param Builder $query
     * @param mixed $orderId
     * @return Builder
     */
    public function scopeFilterByOrderId(Builder $query, $orderId)
    {
        $orderId = (int) $orderId;
        if ($orderId <= 0) {
            return $query;
        }

        return $query->where('order_id', $orderId);
    }

    /**
     * 按退款状态筛选；空字符串透传。
     *
     * @param Builder $query
     * @param mixed $status
     * @return Builder
     */
    public function scopeFilterByStatus(Builder $query, $status)
    {
        $status = (string) $status;
        if ($status === '') {
            return $query;
        }

        return $query->where('status', $status);
    }
}
