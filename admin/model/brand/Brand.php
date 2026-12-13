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

namespace Dou\Admin\Model\Brand;

use Dou\Admin\Model\Concerns\PurgesRelatedOnDelete;
use Dou\Core\Foundation\Configuration\Config;
use Dou\Core\Orm\Builder;
use Dou\Core\Orm\Model;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 后台品牌数据模型
 */
class Brand extends Model
{
    use PurgesRelatedOnDelete;

    protected $table = 'brand';

    /** @var array 列表读取时格式化（image→附件URL、created_at→Y-m-d） */
    protected $casts = array(
        'id' => 'int',
        'sort' => 'int',
        'image' => 'attachment',
        'created_at' => 'datetime:Y-m-d',
    );

    /** @var array 列表批量预热附件 URL */
    protected $prefetchers = array(
        'attachment' => 'image',
    );

    /**
     * 允许批量写入的数据表字段白名单（持久化层）。
     *
     * @var array
     */
    protected $fillable = array(
        'name',
        'class',
        'content',
        'image',
        'keywords',
        'description',
        'sort',
        'created_at',
    );

    /**
     * 按名称关键字模糊筛选；空字符串透传。
     *
     * @param Builder $query
     * @param string $keyword
     * @return Builder
     */
    public function scopeFilterByKeyword(Builder $query, $keyword)
    {
        $keyword = (string) $keyword;
        if ($keyword === '') {
            return $query;
        }

        return $query->where('name', 'LIKE', '%' . $keyword . '%');
    }

    /**
     * 默认列表排序：启用手动排序时 sort ASC, id DESC，否则纯 id DESC。
     *
     * @param Builder $query
     * @return Builder
     */
    public function scopeApplyDefaultOrder(Builder $query)
    {
        $sort = !empty(Config::get('features.sort', false)) ? 'sort ASC, id DESC' : 'id DESC';

        return $query->order($sort);
    }
}
