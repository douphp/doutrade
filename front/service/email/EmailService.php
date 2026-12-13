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

namespace Dou\Front\Service\Email;

use Dou\Core\Foundation\Exception\DomainException;
use Dou\Core\Service\BaseService;
use Dou\Core\Support\Check;
use Dou\Front\Model\Email\Email;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 前台邮件订阅（Ajax JSON）
 */
class EmailService extends BaseService
{
    public function __construct()
    {
    }

    /**
     * @param string $ip
     * @return bool
     */
    public function isWaterByIp($ip)
    {
        return Email::countUnreadByIp($ip) >= 1;
    }

    /**
     * 尝试写入订阅，业务阻断统一抛出 DomainException。
     *
     * @param string $email
     * @param int $userId
     * @param string $ip
     * @param string $addTime datetime 字符串（Y-m-d H:i:s）
     * @return void
     */
    public function subscribeOrMessage($email, $userId, $ip, $addTime)
    {
        if (!Check::email($email)) {
            throw new DomainException(lang('email_email') . lang('is_wrong'));
        }
        if (Email::existsByEmail($email)) {
            throw new DomainException(lang('email_exist'));
        }
        if ($this->isWaterByIp($ip)) {
            throw new DomainException(lang('email_is_water'));
        }
        Email::insertRow(array(
            'user_id' => (int) $userId,
            'email' => $email,
            'ip' => $ip,
            'created_at' => $addTime,
        ));
    }

    /**
     * @param string $email
     * @param int $userId
     * @param string $ip
     * @param string $addTime datetime 字符串（Y-m-d H:i:s）
     * @return string
     */
    public function subscribe($email, $userId, $ip, $addTime)
    {
        $this->subscribeOrMessage($email, $userId, $ip, $addTime);
        return lang('email_subscribe_success');
    }
}
