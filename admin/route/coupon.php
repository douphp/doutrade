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
 * coupon 后台声明式路由
 *
 * 声明 ?route=coupon[/<sub>]/<action> 形态：优惠券主控制器 + CouponLog 领取/使用日志子控制器。
 */

use Dou\Admin\Controller\Coupon\CouponController;
use Dou\Admin\Controller\Coupon\CouponLogController;
use Dou\Core\Web\Routing\Route;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

Route::name('admin.')->compositeModule()->group(function () {
    Route::get('coupon/products', CouponController::class, 'products', 'coupon', 'coupon.products');

    Route::resource('coupon', CouponController::class)
        ->post(['action']);

    Route::group('coupon', CouponLogController::class)
        ->prefix('coupon/log')
        ->sub('log')
        ->get(['index'])
        ->post(['action'])
        ->delete(['destroy']);
});
