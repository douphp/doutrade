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

namespace Dou\Front\Model\Email;

use Dou\Core\Facade\DB;
use Dou\Core\Orm\Model;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 前台邮件订阅表模型
 */
class Email extends Model
{
    protected $table = 'email';

    /**
     * @var array
     */
    protected $fillable = array(
        'user_id',
        'email',
        'ip',
        'status',
        'created_at',
    );

    /**
     * @param string $email
     * @return bool
     */
    public static function existsByEmail($email)
    {
        return (bool) DB::table(static::tableName())->where('email', $email)->exists();
    }

    /**
     * @param string $ip
     * @return int
     */
    public static function countUnreadByIp($ip)
    {
        return (int) DB::table(static::tableName())->where('ip', $ip)->where('status', 0)->count();
    }

    /**
     * @param array $row
     * @return void
     */
    public static function insertRow($row)
    {
        DB::table(static::tableName())->data($row)->insert();
    }
}
