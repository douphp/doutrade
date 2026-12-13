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

/**
 * order 后台声明式路由
 *
 * 声明 ?route=order[/<sub>]/<action> 形态：订单主控制器（支付审核 / 物流 / 对账 / 推荐位）+
 * Report 报表子控制器（销售 / 商品 / 客户 / 支付 / 导出）。
 */

use Dou\Admin\Controller\Order\OrderController;
use Dou\Admin\Controller\Order\ReportController;
use Dou\Core\Web\Routing\Route;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

Route::name('admin.')->compositeModule()->group(function () {
    Route::group('order', OrderController::class)
        ->prefix('order')
        ->get(['index', 'show', 'set'])
        ->post(['pay_check', 'pay_reject', 'settle_manual', 'fail_refund', 'retry_paid', 'tracking', 'action', 'reconcile']);

    Route::group('order', ReportController::class)
        ->prefix('order/report')
        ->sub('report')
        ->get(['index', 'product', 'customer', 'payment', 'export']);
});

Route::post('order/cron', OrderController::class, 'cron', 'order', 'admin.order.cron')
    ->withoutMiddleware(['auth', 'permission', 'workspace', 'csrf']);
