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

namespace Dou\Core\Service\Aftersale;

use Dou\Core\Domain\Aftersale\AftersaleStatus;
use Dou\Core\Facade\DB;
use Dou\Core\Service\BaseService;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 售后超时自动流转（scheduled 入口）。
 *
 * 扫描 expired_at 已到期的售后单，按当前态执行自动动作：
 * - WAITING_RETURN → CANCELLED（买家逾期未寄回，自动撤销）
 * - REFUNDING      → REFUND_FAILED（网关退款长时间无回调，转人工）
 */
class AftersaleAutoFlow extends BaseService
{
    /** @var AftersaleRefundDispatcher */
    private $dispatcher;

    /**
     * @param AftersaleRefundDispatcher $dispatcher 售后操作服务
     */
    public function __construct(AftersaleRefundDispatcher $dispatcher)
    {
        $this->dispatcher = $dispatcher;
    }

    /**
     * 执行一轮超时扫描。
     *
     * @param int $limit 单轮最多处理条数
     * @return int 实际流转条数
     */
    public function run($limit = 200)
    {
        if (!DB::tableExist('aftersale')) {
            return 0;
        }
        $now = date('Y-m-d H:i:s');
        $rows = (array) DB::table('aftersale')
            ->where('expired_at', 'IS NOT NULL')
            ->where('expired_at', '<=', $now)
            ->where('status', 'IN', array(
                AftersaleStatus::WAITING_RETURN,
                AftersaleStatus::REFUNDING,
            ))
            ->order('id ASC')
            ->limit($limit)
            ->select();

        $handled = 0;
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $status = (string) $row['status'];
            switch ($status) {
                case AftersaleStatus::WAITING_RETURN:
                    if ($this->dispatcher->cancel($id, 'system', 0, '')) {
                        $handled++;
                    }
                    break;
                case AftersaleStatus::REFUNDING:
                    if ($this->dispatcher->timeoutRefund($id)) {
                        $handled++;
                    }
                    break;
            }
        }

        return $handled;
    }
}
