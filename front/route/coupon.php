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
 * coupon 模块声明式路由
 *
 * 优惠券入口（需登录）：
 *   - 券中心：/coupon（详情地址重定向回券中心）
 *   - 领取动作：/coupon/claim
 *
 * 会员中心：
 *   - 子控制器 UserController（sub='user'）：/user/coupon（我的优惠券）
 */

use Dou\Core\Web\Routing\Route;
use Dou\Front\Controller\Coupon\CouponController;
use Dou\Front\Controller\Coupon\UserController;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

Route::post('coupon/claim', CouponController::class, 'claim', 'coupon', 'coupon.claim');
Route::simple('coupon', CouponController::class);

Route::group('coupon', UserController::class)
    ->prefix('user/coupon')
    ->sub('user')
    ->get(['index']);
