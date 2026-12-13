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
 * 发起支付请求 DTO。
 *
 * 一次支付尝试对应一行 dou_order_payment 记录；paymentSn 即该行主键（业务流水号），
 * 作为第三方网关的 out_trade_no 传入。orderSn 仅作展示与回查用途。
 */
class PaymentRequest
{
    /** @var string */
    private $pluginId;

    /** @var string */
    private $paymentSn;

    /** @var string */
    private $orderSn;

    /** @var float */
    private $orderAmount;

    /** @var string 订单币种（ISO 4217；空表示插件默认/基准币） */
    private $currencyCode;

    /** @var int */
    private $expiresAt;

    /**
     * @param string $pluginId
     * @param string $paymentSn 支付流水号（dou_order_payment.payment_sn）
     * @param string $orderSn 订单号（dou_order.order_sn）
     * @param mixed $orderAmount 订单币金额
     * @param string $currencyCode 订单币种
     * @param int $expiresAt 支付截止时间戳
     */
    public function __construct($pluginId, $paymentSn, $orderSn, $orderAmount, $currencyCode = '', $expiresAt = 0)
    {
        $this->pluginId = (string) $pluginId;
        $this->paymentSn = (string) $paymentSn;
        $this->orderSn = (string) $orderSn;
        $this->orderAmount = (float) $orderAmount;
        $this->currencyCode = strtoupper(trim((string) $currencyCode));
        $this->expiresAt = (int) $expiresAt;
    }

    /**
     * @return int 支付截止时间戳，0 表示未指定
     */
    public function getExpiresAt()
    {
        return $this->expiresAt;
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

    /**
     * @return string
     */
    public function getOrderSn()
    {
        return $this->orderSn;
    }

    /**
     * @return float
     */
    public function getOrderAmount()
    {
        return $this->orderAmount;
    }

    /**
     * 订单币种代码（空表示插件默认币种）。
     *
     * @return string
     */
    public function getCurrencyCode()
    {
        return $this->currencyCode;
    }
}
