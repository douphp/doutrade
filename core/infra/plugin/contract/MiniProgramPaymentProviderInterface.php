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

use Dou\Core\Infra\Plugin\Dto\MiniProgramPaymentContext;
use Dou\Core\Infra\Plugin\Dto\PaymentRequest;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 小程序支付能力契约（可选实现）。
 *
 * 只有明确声明支持小程序的支付插件才实现本接口；返回的是原生动作描述，
 * 而不是网页 HTML。核心/API 只负责校验、建支付腿与分发。
 */
interface MiniProgramPaymentProviderInterface
{
    /**
     * 小程序发起支付。
     *
     * 返回数组约定：
     *   - type=wxpay    : payment_sn + pay_params（wx.requestPayment 参数）
     *   - type=navigate : payment_sn + page + query（跳转原生页面，如离线付款上传）
     *   - type=paid     : payment_sn（无需再支付）
     *   - type=none     : 无可用动作
     *
     * @param PaymentRequest $request
     * @param MiniProgramPaymentContext $context
     * @return array
     */
    public function startMiniProgram(PaymentRequest $request, MiniProgramPaymentContext $context);
}
