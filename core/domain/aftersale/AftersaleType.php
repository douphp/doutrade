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

namespace Dou\Core\Domain\Aftersale;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 售后类型枚举。
 *
 * - CANCEL_ORDER       已付款未发货的整单取消
 * - REFUND_ONLY        仅退款（数字商品 / 已收货无理由）
 * - REFUND_WITH_RETURN 退货退款（已发货 + 需买家寄回）
 * - EXCHANGE           换货（预留枚举位）
 * - REPAIR             维修（预留枚举位）
 */
class AftersaleType
{
    const CANCEL_ORDER = 'cancel_order';
    const REFUND_ONLY = 'refund_only';
    const REFUND_WITH_RETURN = 'refund_with_return';
    const EXCHANGE = 'exchange';
    const REPAIR = 'repair';

    /**
     * 全部类型值列表。
     *
     * @return array
     */
    public static function all()
    {
        return array(
            self::CANCEL_ORDER,
            self::REFUND_ONLY,
            self::REFUND_WITH_RETURN,
            self::EXCHANGE,
            self::REPAIR,
        );
    }

    /**
     * 是否需要买家寄回。
     *
     * @param string $type
     * @return bool
     */
    public static function requiresReturn($type)
    {
        return (string) $type === self::REFUND_WITH_RETURN;
    }

    /**
     * 判断给定值是否为合法售后类型。
     *
     * @param mixed $type
     * @return bool
     */
    public static function isValid($type)
    {
        return in_array((string) $type, self::all(), true);
    }
}
