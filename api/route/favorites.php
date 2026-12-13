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
 * favorites 接口端声明式路由
 *
 * 声明 /api/?route=favorites[/...] 形态下的收藏 API 映射：
 *   - 主控制器 FavoritesController：index
 *   - 子控制器 UserController（会员侧，sub='user'）：index / store / destroy
 */

use Dou\Api\Controller\Favorites\FavoritesController;
use Dou\Api\Controller\Favorites\UserController;
use Dou\Core\Web\Routing\Route;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

Route::name('api.')->group(function () {
    Route::get('favorites', FavoritesController::class, 'index', 'favorites');

    Route::group('favorites', UserController::class)
        ->prefix('user/favorites')
        ->sub('user')
        ->get(['index'])
        ->post(['store', 'destroy']);
});
