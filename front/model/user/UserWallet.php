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

namespace Dou\Front\Model\User;

use Dou\Core\Orm\Model;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 会员账户快照（user_wallet）：money/point 余额 + 累计统计聚合视图。
 *
 * 主键为 user_id（一会员一行）；流水仍以 dou_money / dou_user_point 为权威，
 * 本表是供列表 / 会员中心快速读取的冷字段快照。
 */
class UserWallet extends Model
{
    protected $table = 'user_wallet';

    protected $primary = 'id';
}
