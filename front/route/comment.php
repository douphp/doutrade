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
 * comment 模块声明式路由
 *
 * 公开评论入口：
 *   - /comment（CommentController::index 仅作登录态分流到会员中心）（Route::simple 展开）
 *
 * 会员中心：
 *   - 子控制器 UserController（sub='user'）：/user/comment（我的评论，GET）/
 *     /user/comment/create（发表评论表单，GET）/ /user/comment（提交评论，POST）
 */

use Dou\Core\Web\Routing\Route;
use Dou\Front\Controller\Comment\CommentController;
use Dou\Front\Controller\Comment\UserController;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

Route::simple('comment', CommentController::class);

Route::resource('comment', UserController::class)
    ->prefix('user/comment')
    ->sub('user')
    ->only(['index', 'create', 'store']);
