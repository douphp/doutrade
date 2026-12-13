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
 * 订单模块能力策略。
 *
 * 充值套餐是现金等价物：到账金额可以高于售价，因此必须同时禁止
 * 余额购买、优惠券、消费积分、分销佣金与退款，否则会形成套利闭环。
 */
class OrderPolicy
{
    /**
     * 现金等价物模块（订单 module 可能存 money_package 或历史 money）。
     *
     * @param mixed $module
     * @return bool
     */
    public static function isCashEquivalent($module)
    {
        $module = (string) $module;

        return in_array($module, array('money_package', 'money'), true);
    }

    public static function canUseCod($module)
    {
        return (string) $module === 'product';
    }

    /**
     * @param mixed $module
     * @return bool
     */
    public static function canUseCoupon($module)
    {
        return !self::isCashEquivalent($module);
    }

    /**
     * @param mixed $module
     * @return bool
     */
    public static function earnsShoppingPoint($module)
    {
        return !self::isCashEquivalent($module);
    }

    /**
     * @param mixed $module
     * @return bool
     */
    public static function earnsDistribution($module)
    {
        return !self::isCashEquivalent($module);
    }

    /**
     * @param mixed $module
     * @return bool
     */
    public static function isRefundable($module)
    {
        return !self::isCashEquivalent($module);
    }

    /**
     * 套餐类商品按一份开通/入账，数量必须归一为 1。
     *
     * @param mixed $module
     * @return bool
     */
    public static function isSinglePurchase($module)
    {
        $module = (string) $module;

        return substr($module, -8) === '_package';
    }
}
