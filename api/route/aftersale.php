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
 * aftersale 接口端声明式路由
 *
 * 声明 /api/?route=aftersale[/...] 形态下的售后 API 映射：
 *   - 主控制器 AftersaleController：index
 *   - 子控制器 UserController（会员侧，sub='user'）：index / apply / apply_post
 *   - 子控制器 WorkController（核销端，sub='work'）：index / show(GET aftersale/work/{id}) / handle
 */

use Dou\Api\Controller\Aftersale\AftersaleController;
use Dou\Api\Controller\Aftersale\UserController;
use Dou\Api\Controller\Aftersale\WorkController;
use Dou\Core\Web\Routing\Route;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

Route::name('api.')->group(function () {
    Route::get('aftersale', AftersaleController::class, 'index', 'aftersale');

    Route::group('aftersale', UserController::class)
        ->prefix('user/aftersale')
        ->sub('user')
        ->get(['index', 'apply'])
        ->post(['apply_post', 'return_ship', 'cancel']);

    Route::resource('aftersale', UserController::class)
        ->prefix('user/aftersale')
        ->sub('user')
        ->key('id')
        ->only(['show']);

    Route::group('aftersale', WorkController::class)
        ->prefix('aftersale/work')
        ->sub('work')
        ->get(['index'])
        ->post(['handle']);

    Route::resource('aftersale', WorkController::class)
        ->prefix('aftersale/work')
        ->sub('work')
        ->key('id')
        ->only(['show']);
});
