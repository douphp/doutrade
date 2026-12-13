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
 * coupon 接口端声明式路由
 *
 * 声明 /api/?route=coupon[/...] 形态下的优惠券 API 映射：
 *   - 主控制器 CouponController：index / claim
 *   - 子控制器 UserController（会员侧，sub='user'）：index
 */

use Dou\Api\Controller\Coupon\CouponController;
use Dou\Api\Controller\Coupon\UserController;
use Dou\Core\Web\Routing\Route;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

Route::name('api.')->group(function () {
    Route::get('coupon', CouponController::class, 'index', 'coupon');
    Route::post('coupon/claim', CouponController::class, 'claim', 'coupon');

    Route::group('coupon', UserController::class)
        ->prefix('user/coupon')
        ->sub('user')
        ->get(['index']);
});
