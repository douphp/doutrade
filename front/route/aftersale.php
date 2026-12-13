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
 * aftersale 会员中心声明式路由
 *
 * 声明 /user/aftersale[/<动作>] 形态下的会员售后动作映射：
 * index（我的售后，GET）/ create（申请表单，GET）/ store（提交申请，POST）/
 * show（售后详情，GET prefix/{id}）/ return_ship（回寄信息，POST extra）/ cancel（撤销申请，POST extra）。
 * 售后无 edit/update/destroy 成员级写动作（撤销/回寄为领域命令，作 extra 保留 prefix/<action>）。
 *
 * show 必须经 only() 显式开启（Route::resource 默认动作集不含 show）；漏开会让
 * route('aftersale.user.show') 落到非声明式兜底，列表详情链接指向不存在的 URL。
 */

use Dou\Core\Web\Routing\Route;
use Dou\Front\Controller\Aftersale\UserController;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

Route::resource('aftersale', UserController::class)
    ->prefix('user/aftersale')
    ->sub('user')
    ->key('id')
    ->only(['index', 'create', 'store', 'show'])
    ->post(['return_ship', 'cancel']);
