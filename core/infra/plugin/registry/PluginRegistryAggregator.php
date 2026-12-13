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

namespace Dou\Core\Infra\Plugin\Registry;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 三类插件注册中心的聚合器。
 *
 * 前台 PluginController 依赖该聚合器按 plugin_group 派发到对应 Registry。
 */
class PluginRegistryAggregator
{
    /** @var PaymentPluginRegistry */
    private $payment;

    /** @var ConnectPluginRegistry */
    private $connect;

    /** @var ShippingPluginRegistry */
    private $shipping;

    /**
     * @param PaymentPluginRegistry $payment
     * @param ConnectPluginRegistry $connect
     * @param ShippingPluginRegistry $shipping
     */
    public function __construct(
        PaymentPluginRegistry $payment,
        ConnectPluginRegistry $connect,
        ShippingPluginRegistry $shipping
    ) {
        $this->payment = $payment;
        $this->connect = $connect;
        $this->shipping = $shipping;
    }

    /**
     * 返回 payment Registry。
     *
     * @return PaymentPluginRegistry
     */
    public function payment()
    {
        return $this->payment;
    }

    /**
     * 返回 connect Registry。
     *
     * @return ConnectPluginRegistry
     */
    public function connect()
    {
        return $this->connect;
    }

    /**
     * 返回 shipping Registry。
     *
     * @return ShippingPluginRegistry
     */
    public function shipping()
    {
        return $this->shipping;
    }

    /**
     * 解析插件 ID 所属 group。
     *
     * @param string $pluginId
     * @return string '' / payment / connect / shipping
     */
    public function group($pluginId)
    {
        if ($this->payment->has($pluginId)) {
            return 'payment';
        }
        if ($this->connect->has($pluginId)) {
            return 'connect';
        }
        if ($this->shipping->has($pluginId)) {
            return 'shipping';
        }
        return '';
    }

    /**
     * 合并三类 Registry 的所有 meta。
     *
     * @return array
     */
    public function allMeta()
    {
        return array_merge(
            $this->payment->allMeta(),
            $this->connect->allMeta(),
            $this->shipping->allMeta()
        );
    }
}
