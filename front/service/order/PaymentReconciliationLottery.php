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

namespace Dou\Front\Service\Order;

use Dou\Core\Foundation\Configuration\Config;
use Dou\Core\Service\BaseService;
use Dou\Core\Service\Order\OrderScheduledTasks;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 固定调度尚未运行时，从前台请求抽样触发订单任务。
 */
class PaymentReconciliationLottery extends BaseService
{
    /** @var OrderScheduledTasks */
    private $scheduler;

    /**
     * @param OrderScheduledTasks $scheduler 订单任务服务
     */
    public function __construct(OrderScheduledTasks $scheduler)
    {
        $this->scheduler = $scheduler;
    }

    /**
     * 按现有站点参数抽样，在请求结束后触发一轮任务。
     *
     * @return bool
     */
    public function tryTrigger()
    {
        if (!Config::get('features.order', false) || Config::get('param.payment_reconcile_lottery_off', false)
            || $this->scheduler->hasRecentSchedule()) {
            return false;
        }
        $denom = (int) Config::get('param.payment_reconcile_lottery_denom', 20);
        if (mt_rand(1, $denom > 0 ? $denom : 20) !== 1) {
            return false;
        }

        $scheduler = $this->scheduler;
        $limit = (int) Config::get('param.payment_reconcile_batch_limit', 50);
        register_shutdown_function(function () use ($scheduler, $limit) {
            if (function_exists('session_write_close')) {
                session_write_close();
            }
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            $scheduler->runBatch('traffic', $limit > 0 ? $limit : 50);
        });
        return true;
    }
}
