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
 * user 后台声明式路由
 *
 * 声明 ?route=user[/<sub>]/<action> 形态：会员主控制器 + 联系字段 / 等级 / 操作日志三个子控制器。
 */

use Dou\Admin\Controller\User\ContactController;
use Dou\Admin\Controller\User\LevelController;
use Dou\Admin\Controller\User\LevelLogController;
use Dou\Admin\Controller\User\LogController;
use Dou\Admin\Controller\User\UserController;
use Dou\Core\Web\Routing\Route;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

Route::name('admin.')->compositeModule()->group(function () {
    Route::resource('user', UserController::class)
        ->get(['set'])
        ->post(['action', 'set_status']);

    Route::resource('user', ContactController::class)
        ->prefix('user/contact')
        ->sub('contact')
        ->except(['create', 'store']);

    Route::resource('user', LevelController::class)
        ->prefix('user/level')
        ->sub('level');

    Route::group('user', LevelLogController::class)
        ->prefix('user/level_log')
        ->sub('level_log')
        ->get(['index']);

    Route::group('user', LogController::class)
        ->prefix('user/log')
        ->sub('log')
        ->get(['index']);
});
