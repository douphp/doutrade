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

namespace Dou\Front\Service\View;

use Dou\Core\Service\BaseService;
use Dou\Core\Service\Order\OrderItemQuery;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 订单项视图装配器（前台 shell 层）。
 *
 * 给 {@see OrderItemQuery::getOrderItem()} 返回的原始订单明细，按显式 $userId
 * 叠加 `comment_url` 字段：若该 order_item 仍可评价，给出评价提交 URL，
 * 否则置空串。
 *
 * 把「能否评价 + 评价 URL」这种依赖 user 上下文的视图字段从 core 移到 shell，
 * 让 core 的 OrderItemQuery 保持「与查看者身份无关」的纯数据装配责任。
 */
class OrderItemDecorator extends BaseService
{
    /** @var OrderItemQuery */
    private $itemQuery;

    /**
     * @param OrderItemQuery $itemQuery 核心订单项读模型
     */
    public function __construct(OrderItemQuery $itemQuery)
    {
        $this->itemQuery = $itemQuery;
    }

    /**
     * 给批量订单项追加 comment_url。
     *
     * @param array $items 来自 OrderItemQuery::getOrderItem() 的原始数组
     * @param int $userId 显式登录会员 ID；<=0 时所有 comment_url 置空串
     * @return array 同结构，新增/覆盖 comment_url 字段
     */
    public function decorate(array $items, $userId)
    {
        $userId = (int) $userId;
        if (empty($items)) {
            return $items;
        }

        foreach ($items as &$item) {
            $canComment = $userId > 0
                ? $this->itemQuery->ifCanComment($item['id'], $userId)
                : false;
            $item['comment_url'] = $canComment
                ? route('comment.user.create', array(), array('query' => array('order_item_id' => $item['id'])))
                : '';
        }
        unset($item);

        return $items;
    }
}
