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

use Dou\Core\Orm\Builder;
use Dou\Core\Orm\Model;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 会员标签（user_tag）：一会员多标签，供后台运营分群。
 */
class UserTag extends Model
{
    protected $table = 'user_tag';

    /**
     * 按会员过滤。
     *
     * @param Builder $query
     * @param int $userId
     * @return Builder
     */
    public function scopeFilterByUser(Builder $query, $userId)
    {
        $userId = (int) $userId;
        if ($userId <= 0) {
            return $query;
        }
        return $query->where('user_id', $userId);
    }

    /**
     * 按标签过滤。
     *
     * @param Builder $query
     * @param string $tag
     * @return Builder
     */
    public function scopeFilterByTag(Builder $query, $tag)
    {
        $tag = (string) $tag;
        if ($tag === '') {
            return $query;
        }
        return $query->where('tag', $tag);
    }
}
