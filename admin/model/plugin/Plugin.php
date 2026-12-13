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

namespace Dou\Admin\Model\Plugin;

use Dou\Core\Facade\DB;
use Dou\Core\Orm\Model;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 插件表（plugin）
 */
class Plugin extends Model
{
    protected $table = 'plugin';
    protected $primary = 'slug';

    /**
     * 允许批量写入的字段（持久化层）。
     *
     * @var array
     */
    protected $fillable = array(
        'slug',
        'name',
        'config',
        'plugin_group',
        'allow_client',
        'description',
    );

    /**
     * @param string $uniqueId
     * @return array|null
     */
    public static function findByUniqueId($uniqueId)
    {
        return static::where('slug', $uniqueId)->first();
    }

    /**
     * @param string $uniqueId
     * @return mixed
     */
    public static function getNameByUniqueId($uniqueId)
    {
        return DB::table(static::tableName())->where('slug', $uniqueId)->value('name');
    }

    /**
     * @param string $uniqueId
     * @return mixed
     */
    public static function getEnabledUniqueId($uniqueId)
    {
        return DB::table(static::tableName())->where('slug', $uniqueId)->value('slug');
    }
}
