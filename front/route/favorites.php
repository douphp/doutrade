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
 * favorites 会员中心声明式路由
 *
 * 声明 /user/favorites[/<动作>] 形态下的会员收藏动作映射：index（我的收藏）/
 * store（加入收藏，AJAX）/ delete（取消收藏，AJAX）。
 *
 * store / delete 的出站 URL 经 core/utility/Fix.php 统一注入给前端 JS。
 */

use Dou\Core\Web\Routing\Route;
use Dou\Front\Controller\Favorites\UserController;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

Route::resource('favorites', UserController::class)
    ->prefix('user/favorites')
    ->sub('user')
    ->only(['index', 'store', 'destroy']);
