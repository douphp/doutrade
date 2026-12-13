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
 * point 模块声明式路由
 *
 * 公开积分商城入口：
 *   - 商品列表 / 详情：/point、/point/{id}（Route::simple 展开）
 *
 * 会员中心：
 *   - 子控制器 UserController（sub='user'）：/user/point（我的积分）
 */

use Dou\Core\Web\Routing\Route;
use Dou\Front\Controller\Point\PointController;
use Dou\Front\Controller\Point\UserController;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

Route::simple('point', PointController::class);

Route::group('point', UserController::class)
    ->prefix('user/point')
    ->sub('user')
    ->get(['index']);
