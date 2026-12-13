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

namespace Dou\Front\Model\User;

use Dou\Core\Orm\Model;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 前台会员数据模型（user 表）。
 */
class User extends Model
{
    protected $table = 'user';
    protected $primary = 'id';

    /** @var array */
    protected $casts = array(
        'id' => 'int',
        'status' => 'string',
        'login_count' => 'int',
        'created_at' => 'datetime:Y-m-d',
    );

    /** @var array */
    protected $fillable = array(
        'user_sn',
        'level_id',
        'direct_user_id',
        'indirect_user_id',
        'mobile',
        'email',
        'password',
        'token',
        'token_expires_at',
        'reset_token',
        'reset_token_expires_at',
        'sex',
        'nickname',
        'avatar',
        'pay_code',
        'pay_code_updated_at',
        'login_count',
        'login_fail_count',
        'login_locked_at',
        'status',
        'created_at',
    );
}
