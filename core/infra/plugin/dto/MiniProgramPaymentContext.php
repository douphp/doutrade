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
 * 小程序支付上下文。
 *
 * AppID 来自小程序模块配置，商户号/密钥由支付插件自行读取；
 * openid 来自小程序登录后的 user_sns，不是配置项。
 */
class MiniProgramPaymentContext
{
    /** @var string */
    private $openid;

    /** @var string */
    private $appid;

    /** @var int */
    private $userId;

    /**
     * @param string $openid
     * @param string $appid
     * @param int $userId
     */
    public function __construct($openid = '', $appid = '', $userId = 0)
    {
        $this->openid = trim((string) $openid);
        $this->appid = trim((string) $appid);
        $this->userId = (int) $userId;
    }

    /**
     * @return string
     */
    public function getOpenid()
    {
        return $this->openid;
    }

    /**
     * @return string
     */
    public function getAppid()
    {
        return $this->appid;
    }

    /**
     * @return int
     */
    public function getUserId()
    {
        return $this->userId;
    }
}
