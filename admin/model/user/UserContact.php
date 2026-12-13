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

namespace Dou\Admin\Model\User;

use Dou\Core\Orm\Model;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 会员联系人（user_contact）：后台预约联系人与会员联系人共用同一张表。
 */
class UserContact extends Model
{
    protected $table = 'user_contact';
    protected $primary = 'id';

    /** @var array */
    protected $casts = array(
        'id' => 'int',
        'user_id' => 'int',
        'is_default' => 'int',
        'sort' => 'int',
        'created_at' => 'datetime:Y-m-d H:i:s',
    );

    /** @var array */
    protected $fillable = array(
        'user_id',
        'name',
        'phone',
        'id_card',
        'province',
        'city',
        'district',
        'address',
        'tag',
        'is_default',
        'sort',
        'created_at',
    );
}
