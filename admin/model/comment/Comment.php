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

namespace Dou\Admin\Model\Comment;

use Dou\Core\Facade\DB;
use Dou\Core\Orm\Builder;
use Dou\Core\Orm\Model;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 后台评论数据模型
 */
class Comment extends Model
{
    /** @var string */
    protected $table = 'comment';

    /** @var array */
    protected $casts = array(
        'id' => 'int',
        'reply_id' => 'int',
        'user_id' => 'int',
        'item_id' => 'int',
        'order_item_id' => 'int',
        'if_show' => 'int',
        'if_read' => 'int',
        'anonymous' => 'int',
        'star' => 'int',
        'created_at' => 'datetime:Y-m-d H:i',
    );

    /** @var array */
    protected $fillable = array(
        'reply_id',
        'from',
        'user_id',
        'order_item_id',
        'module',
        'item_id',
        'content',
        'star',
        'anonymous',
        'ip',
        'if_show',
        'if_read',
        'created_at',
    );

    /**
     * 仅取主贴（reply_id = 0）。
     *
     * @param Builder $query
     * @return Builder
     */
    public function scopeWhereRoot(Builder $query)
    {
        return $query->where('reply_id', 0);
    }

    /**
     * @param int $id
     * @return \Dou\Core\Orm\Model|null
     */
    public static function findById($id)
    {
        return static::where('id', (int) $id)->first();
    }

    /**
     * @param int $replyId
     * @return \Dou\Core\Orm\Model|null
     */
    public static function findReplyByReplyId($replyId)
    {
        return static::field('content, created_at')
            ->where('reply_id', (int) $replyId)
            ->first();
    }

    /**
     * @param string $module
     * @param int $itemId
     * @return string
     */
    public static function findItemName($module, $itemId)
    {
        $field = DB::fieldExist($module, 'title') ? 'title' : 'name';
        $name = DB::table($module)->where('id', (int) $itemId)->value($field);

        return $name ? $name : '';
    }

    /**
     * @param int $userId
     * @return string
     */
    public static function findNicknameByUserId($userId)
    {
        $nickname = DB::table('user')->where('id', (int) $userId)->value('nickname');
        return $nickname ? $nickname : '';
    }

    /**
     * @param int $id
     * @return void
     */
    public static function markRead($id)
    {
        static::where('id', (int) $id)->update(array('if_read' => 1));
    }

    /**
     * @param int $id
     * @return int
     */
    public static function toggleShow($id)
    {
        $ifShow = (int) DB::table(static::tableName())->where('id', (int) $id)->value('if_show');
        $ifShow = $ifShow ? 0 : 1;
        static::where('id', (int) $id)->update(array('if_show' => $ifShow));

        return $ifShow;
    }

    /**
     * @param array $data
     * @return void
     */
    public static function insertReply(array $data)
    {
        static::create($data);
    }

    /**
     * @param array $ids
     * @return void
     */
    public static function deleteByIds(array $ids)
    {
        DB::table(static::tableName())->where('id', 'IN', $ids)->delete();
    }
}
