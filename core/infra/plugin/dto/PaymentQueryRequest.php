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

namespace Dou\Core\Infra\Plugin\Dto;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 主动查询支付状态请求 DTO（对账机制使用）。
 *
 * 由 OrderReconciliation 周期性扫 dou_order_payment 中 status=pending 的行，传入本 DTO
 * 调用 provider 的 query()；provider 实现需把 paymentSn 作为 out_trade_no 提交给
 * 第三方网关。
 */
class PaymentQueryRequest
{
    /** @var string */
    private $pluginId;

    /** @var string */
    private $paymentSn;

    /**
     * @param string $pluginId
     * @param string $paymentSn
     */
    public function __construct($pluginId, $paymentSn)
    {
        $this->pluginId = (string) $pluginId;
        $this->paymentSn = (string) $paymentSn;
    }

    /**
     * @return string
     */
    public function getPluginId()
    {
        return $this->pluginId;
    }

    /**
     * @return string
     */
    public function getPaymentSn()
    {
        return $this->paymentSn;
    }
}
