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

namespace Dou\Admin\Model\Coupon;

use Dou\Core\Facade\DB;
use Dou\Core\Orm\Builder;
use Dou\Core\Orm\Model;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 优惠券领取/使用记录表（coupon_log）
 */
class CouponLog extends Model
{
    protected $table = 'coupon_log';
    protected $primary = 'id';

    /** @var array */
    protected $casts = array(
        'id' => 'int',
        'user_id' => 'int',
        'coupon_id' => 'int',
        'status' => 'data_lang:coupon_log_status_',
        'claimed_at' => 'datetime:Y-m-d',
        'created_at' => 'datetime:Y-m-d',
    );

    /**
     * 按券筛选；空字符串/null 透传。
     *
     * @param Builder $query
     * @param mixed $couponId
     * @return Builder
     */
    public function scopeFilterByCouponId(Builder $query, $couponId)
    {
        if ($couponId === '' || $couponId === null) {
            return $query;
        }

        return $query->where('coupon_id', $couponId);
    }

    /**
     * 按 used_at 起始时间筛选；空字符串透传。
     *
     * @param Builder $query
     * @param string $timeStart
     * @return Builder
     */
    public function scopeFilterByUsedAfter(Builder $query, $timeStart)
    {
        $timeStart = (string) $timeStart;
        if ($timeStart === '') {
            return $query;
        }

        return $query->where('used_at', '>', strtotime($timeStart));
    }

    /**
     * 按 used_at 结束时间筛选；空字符串透传。
     *
     * @param Builder $query
     * @param string $timeEnd
     * @return Builder
     */
    public function scopeFilterByUsedBefore(Builder $query, $timeEnd)
    {
        $timeEnd = (string) $timeEnd;
        if ($timeEnd === '') {
            return $query;
        }

        return $query->where('used_at', '<', strtotime($timeEnd));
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
     * @param array $ids
     * @return mixed
     */
    public static function deleteWhereIdIn(array $ids)
    {
        if (empty($ids)) {
            return false;
        }
        return DB::table(static::tableName())->where('id', 'IN', $ids)->delete();
    }
}
