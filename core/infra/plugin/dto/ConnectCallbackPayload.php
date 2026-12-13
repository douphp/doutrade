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
 * 第三方登录回跳上下文 DTO。
 */
class ConnectCallbackPayload
{
    /** @var string */
    private $pluginId;

    /** @var array */
    private $query;

    /** @var array|null 当前已登录会员（用于绑定流程，未登录为 null） */
    private $userProfile;

    /**
     * @param string $pluginId
     * @param array $query
     * @param array|null $userProfile
     */
    public function __construct($pluginId, array $query, $userProfile = null)
    {
        $this->pluginId = (string) $pluginId;
        $this->query = $query;
        $this->userProfile = is_array($userProfile) ? $userProfile : null;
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
    public function getQuery()
    {
        return $this->query;
    }

    /**
     * @return array|null
     */
    public function getUserProfile()
    {
        return $this->userProfile;
    }
}
