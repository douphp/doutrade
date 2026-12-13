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

namespace Dou\Admin\Model\Order;

use Dou\Core\Orm\Model;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 订单条目（order_item）后台模型。
 *
 * 复杂视图装配（评论 url、模块图片、积分展示）仍由 OrderItemQuery / OrderItemDecorator 承担；
 * 本模型仅作为 Order::items() HasMany 的目标 + 必要 casts。
 */
class OrderItem extends Model
{
    protected $table = 'order_item';
    protected $primary = 'id';

    /** @var array */
    protected $casts = array(
        'id' => 'int',
        'order_id' => 'int',
        'user_id' => 'int',
        'item_id' => 'int',
        'item_number' => 'int',
        'category_id' => 'int',
    );
}
