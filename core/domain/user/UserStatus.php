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

namespace Dou\Core\Domain\User;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 会员状态枚举与表驱动迁移校验。
 *
 * 字符串状态枚举；合法迁移由 canTransit 表驱动（模式同 {@see \Dou\Core\Domain\Order\OrderStatus}）。
 * 对应 dou_user.status：历史整数 1 = 正常 → ACTIVE、0 = 停用 → SUSPENDED。
 *
 * 状态语义：
 * - ACTIVE      正常（可登录、可下单）
 * - SUSPENDED   被管理员停用（可被恢复为 ACTIVE）
 * - DEACTIVATED 注销（终态，账户失效，不可恢复）
 *
 * 注：方案曾含 PENDING_VERIFICATION（待验证），因当前无邮箱/手机强验证落地业务而裁剪，
 * 需要时再补枚举位与对应迁移边。
 */
class UserStatus
{
    const ACTIVE = 'active';
    const SUSPENDED = 'suspended';
    const DEACTIVATED = 'deactivated';

    /**
     * 合法状态迁移表。键 = from，值 = 允许的 to 列表。
     *
     * @var array
     */
    private static $transitions = array(
        self::ACTIVE => array(self::SUSPENDED, self::DEACTIVATED),
        self::SUSPENDED => array(self::ACTIVE, self::DEACTIVATED),
        self::DEACTIVATED => array(),
    );

    /**
     * 校验状态迁移是否合法。
     *
     * @param string $from
     * @param string $to
     * @return bool
     */
    public static function canTransit($from, $to)
    {
        $from = (string) $from;
        $to = (string) $to;
        if (!isset(self::$transitions[$from])) {
            return false;
        }
        return in_array($to, self::$transitions[$from], true);
    }

    /**
     * 全部状态值列表。
     *
     * @return array
     */
    public static function all()
    {
        return array(
            self::ACTIVE,
            self::SUSPENDED,
            self::DEACTIVATED,
        );
    }

    /**
     * 判断给定值是否为合法会员状态。
     *
     * @param mixed $status
     * @return bool
     */
    public static function isValid($status)
    {
        return in_array((string) $status, self::all(), true);
    }

    /**
     * 归一历史/脏数据状态：整数 1/0 与空值兼容，未知值保守按 suspended 处理。
     *
     * @param mixed $value
     * @return string
     */
    public static function normalize($value)
    {
        if ($value === true) {
            return self::ACTIVE;
        }
        if ($value === false) {
            return self::SUSPENDED;
        }

        $value = (string) $value;
        if ($value === '' || $value === '1' || $value === self::ACTIVE) {
            return self::ACTIVE;
        }
        if ($value === '0' || $value === self::SUSPENDED) {
            return self::SUSPENDED;
        }
        if ($value === self::DEACTIVATED) {
            return self::DEACTIVATED;
        }

        return self::SUSPENDED;
    }
}
