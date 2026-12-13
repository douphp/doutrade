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

namespace Dou\Core\Infra\Plugin\Contract;

use Dou\Core\Infra\Plugin\Dto\PaymentCallbackPayload;
use Dou\Core\Infra\Plugin\Dto\PaymentRequest;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 支付插件 Provider 统一契约。
 */
interface PaymentPluginProviderInterface
{
    /**
     * 插件唯一 ID（对应 plugin.slug）
     *
     * @return string
     */
    public function pluginId();

    /**
     * 插件元信息（用于后台管理、列表展示、配置 schema）
     *
     * @return array
     */
    public function meta();

    /**
     * 发起支付
     *
     * @param PaymentRequest $request
     * @return string HTML 内容
     */
    public function start(PaymentRequest $request);

    /**
     * 异步回调
     *
     * @param PaymentCallbackPayload $payload
     * @return string|\Dou\Core\Web\Http\Response 网关正文或包含 HTTP 状态的应答
     */
    public function notify(PaymentCallbackPayload $payload);

    /**
     * 同步回跳处理
     *
     * @param PaymentCallbackPayload $payload
     * @return string 跳转 URL
     */
    public function finish(PaymentCallbackPayload $payload);
}
