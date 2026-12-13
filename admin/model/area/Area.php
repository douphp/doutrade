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

namespace Dou\Admin\Model\Area;

use Dou\Admin\Model\Concerns\PurgesRelatedOnDelete;
use Dou\Core\Facade\DB;
use Dou\Core\Orm\Model;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 后台地区数据访问
 */
class Area extends Model
{
    use PurgesRelatedOnDelete;

    protected $table = 'area';

    /**
     * 允许批量写入的数据表字段白名单（持久化层）。
     *
     * @var array
     */
    protected $fillable = array(
        'parent_id',
        'lang',
        'name',
        'sort',
    );

    /**
     * 是否存在子地区
     *
     * @param int $id
     * @return bool
     */
    public static function hasChildArea($id)
    {
        return (bool) DB::table('area')->where('parent_id', (int) $id)->value('id');
    }
}
