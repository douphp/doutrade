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

namespace Dou\Core\Service\User;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 会员审计日志 `action` 列常量集合（dou_user_log.action）。
 *
 * 与 {@see \Dou\Core\Service\Audit\AuditService::writeUserLog} 的 `$action` 入参一一对应；
 * 后台筛选下拉 {@see \Dou\Admin\Service\User\LogService::actionOptions} 与
 * 最近登录查询 {@see \Dou\Core\Service\User\UserLogQuery} 均以此为单一字典源。
 *
 * 常量值由历史落库格式保留方括号包裹（`[LOGIN_SUCCESS]` 等），便于与已落库数据兼容；
 * 新增 action 仅在末尾追加常量并同步加入 {@see all()}。
 */
class UserLogAction
{
    /** 会员登录成功 */
    const LOGIN_SUCCESS = '[LOGIN_SUCCESS]';

    /** 会员登录失败（任意失败原因） */
    const LOGIN_FAIL = '[LOGIN_FAIL]';

    /** 会员基础资料编辑（联系方式 / 头像 / 昵称等） */
    const EDIT_INFO = '[EDIT_INFO]';

    /** 会员主动修改密码 */
    const PASSWORD_CHANGE = '[PASSWORD_CHANGE]';

    /** 管理员变更会员状态（封禁 / 解禁 / 注销） */
    const SET_STATUS = '[SET_STATUS]';

    /**
     * 所有 action 候选（按定义顺序），供后台筛选下拉与白名单校验使用。
     *
     * @return array<int, string>
     */
    public static function all()
    {
        return array(
            self::LOGIN_SUCCESS,
            self::LOGIN_FAIL,
            self::EDIT_INFO,
            self::PASSWORD_CHANGE,
            self::SET_STATUS,
        );
    }
}
