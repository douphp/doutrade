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

use Dou\Core\Facade\DB;
use Dou\Core\Orm\Model;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 会员等级表（user_level）。
 */
class UserLevel extends Model
{
    protected $table = 'user_level';
    protected $primary = 'id';

    /**
     * 允许批量写入的数据表字段白名单（持久化层）。
     *
     * 说明：
     * - 此处仅声明 user_level 表真实字段，供 Model::fill() 过滤入库数据使用。
     * - 不承担请求参数校验职责；表单校验规则请见 LevelFormRequest::rules()。
     * - 仅用于请求层的控制参数（如 confirm）不应放在此处。
     *
     * @var array
     */
    protected $fillable = array(
        'name',
        'upgrade_type',
        'upgrade_condition',
        'good_discount',
        'icon',
        'created_at',
    );

    /**
     * 按 level_id 升序的等级全量列表。
     *
     * @return array
     */
    public static function selectAllOrdered()
    {
        return static::order('id ASC')->get();
    }

    /**
     * 名称查询。
     *
     * @param int|string $levelId
     * @return mixed
     */
    public static function getNameById($levelId)
    {
        return DB::table(static::tableName())->where('id', $levelId)->value('name');
    }

    /**
     * 按等级名称取 level_id。
     *
     * @param string $name
     * @return int
     */
    public static function getLevelIdByName($name)
    {
        $v = DB::table(static::tableName())->where('name', $name)->value('id');
        return $v ? (int) $v : 0;
    }
}
