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
 * 支付回调上下文 DTO。
 */
class PaymentCallbackPayload
{
    /** @var string */
    private $pluginId;

    /** @var array */
    private $requestData;

    /** @var string 原始请求字节，验签前不得重新编码 */
    private $rawBody;

    /** @var array 小写请求头名 => 值 */
    private $headers;

    /**
     * @param string $pluginId
     * @param array $requestData
     * @param string $rawBody 未解析的原始请求体
     * @param array $headers 请求头
     */
    public function __construct($pluginId, array $requestData, $rawBody = '', array $headers = array())
    {
        $this->pluginId = (string) $pluginId;
        $this->requestData = $requestData;
        $this->rawBody = (string) $rawBody;
        $this->headers = array();
        foreach ($headers as $name => $value) {
            $this->headers[strtolower(str_replace('_', '-', (string) $name))] = $value;
        }
    }

    /**
     * @return string
     */
    public function getPluginId()
    {
        return $this->pluginId;
    }

    /**
     * @return array
     */
    public function getRequestData()
    {
        return $this->requestData;
    }

    /**
     * 获取未解析的原始请求体。
     *
     * @return string 原始请求字节
     */
    public function getRawBody()
    {
        return $this->rawBody;
    }

    /**
     * 按名称读取请求头，名称大小写与下划线不敏感。
     *
     * @param string $name 请求头名称
     * @param mixed $default 未命中时的默认值
     * @return mixed 请求头值或默认值
     */
    public function getHeader($name, $default = '')
    {
        $name = strtolower(str_replace('_', '-', (string) $name));
        return isset($this->headers[$name]) ? $this->headers[$name] : $default;
    }
}
