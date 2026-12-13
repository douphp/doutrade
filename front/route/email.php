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
 * email 邮件订阅声明式路由
 *
 * 公开入口：
 *   - /email（EmailController::index 兜底回首页）（Route::simple 展开）
 *   - POST /email（EmailController::store 订阅提交 AJAX JSON，theme/default/js/dou.js 中 POST 端点）
 */

use Dou\Core\Web\Routing\Route;
use Dou\Front\Controller\Email\EmailController;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

Route::post('email', EmailController::class, 'store', 'email', 'email.store');
Route::simple('email', EmailController::class);
