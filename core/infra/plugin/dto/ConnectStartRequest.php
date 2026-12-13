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
 * 第三方登录发起请求 DTO。
 */
class ConnectStartRequest
{
    /** @var string */
    private $pluginId;

    /** @var string */
    private $returnUrl;

    /**
     * @param string $pluginId
     * @param string $returnUrl 登录完成后期望落地的业务 URL（可空）
     */
    public function __construct($pluginId, $returnUrl = '')
    {
        $this->pluginId = (string) $pluginId;
        $this->returnUrl = (string) $returnUrl;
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
    public function getReturnUrl()
    {
        return $this->returnUrl;
    }
}
