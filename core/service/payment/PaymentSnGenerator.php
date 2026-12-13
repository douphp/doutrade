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

namespace Dou\Core\Service\Payment;

use Dou\Core\Facade\DB;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 支付流水号生成器。
 *
 * 生成规则：`P` + `YmdHis`（14 位）+ 8 位随机数 = 23 位。
 *
 * 与 order_sn（20 位数字）格式不同，方便日志/排查时一眼区分。重名时回退重生成。
 * 该流水号作为第三方网关的 `out_trade_no` 传入，确保"一个订单多次支付尝试"
 * 在第三方侧也能精准对应到本地的 payment 行。
 */
class PaymentSnGenerator
{
    /**
     * 生成一个唯一的 payment_sn。
     *
     * @return string
     */
    public function generate()
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $sn = 'P' . date('YmdHis') . str_pad((string) mt_rand(0, 99999999), 8, '0', STR_PAD_LEFT);
            $exists = DB::table('order_payment')
                ->where('payment_sn', $sn)
                ->exists();
            if (!$exists) {
                return $sn;
            }
            usleep(1000);
        }

        // 时间 + 随机数连续冲突时追加高熵后缀，避免递归无限重试
        return 'P' . date('YmdHis')
            . str_pad((string) mt_rand(0, 99999999), 8, '0', STR_PAD_LEFT)
            . substr(md5(uniqid('', true)), 0, 8);
    }
}
