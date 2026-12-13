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

namespace Dou\Front\Model\Comment;

use Dou\Core\Facade\DB;
use Dou\Core\Orm\Builder;
use Dou\Core\Orm\Model;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 前台评论数据模型
 */
class Comment extends Model
{
    protected $table = 'comment';

    /** @var array */
    protected $casts = array(
        'id' => 'int',
        'user_id' => 'int',
        'item_id' => 'int',
        'order_item_id' => 'int',
        'anonymous' => 'int',
        'star' => 'int',
        'if_show' => 'int',
        'if_read' => 'int',
        'created_at' => 'datetime:Y-m-d H:i',
    );

    /**
     * 按会员筛选；$userId <= 0 时透传。
     *
     * @param Builder $query
     * @param mixed $userId
     * @return Builder
     */
    public function scopeFilterByUserId(Builder $query, $userId)
    {
        $userId = (int) $userId;
        if ($userId <= 0) {
            return $query;
        }

        return $query->where('user_id', $userId);
    }

    /**
     * 默认列表排序：id DESC。
     *
     * @param Builder $query
     * @return Builder
     */
    public function scopeApplyDefaultOrder(Builder $query)
    {
        return $query->order('id DESC');
    }

    /**
     * @param int $orderItemId
     * @return array|null
     */
    public static function findOrderItem($orderItemId)
    {
        return DB::table('order_item')->where('id', (int) $orderItemId)->find();
    }
}
