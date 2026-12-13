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

namespace Dou\Admin\Service\User;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 会员导出列声明。
 *
 * 只描述「导出哪些列、表头文案、值如何格式化」，读写能力全部由
 * {@see \Dou\Vendor\Excel\Excel} 承担，本类不接触文件与数据库。
 */
class UserExcelDefinition
{
    /**
     * 导出字段（顺序即 Excel 列顺序）。
     *
     * @return array
     */
    public static function fields()
    {
        return array('email', 'nickname', 'mobile', 'contact', 'address', 'postcode', 'sex');
    }

    /**
     * 表头行。
     *
     * @return array
     */
    public static function head()
    {
        $head = array();
        foreach (self::fields() as $field) {
            $head[] = lang('user_' . $field);
        }

        return $head;
    }

    /**
     * 单行数据（$user 为会员属性与默认联系人快照合并后的数组）。
     *
     * @param array $user
     * @return array
     */
    public static function row(array $user)
    {
        $line = array();
        foreach (self::fields() as $field) {
            $value = isset($user[$field]) ? $user[$field] : '';
            if ($field === 'sex') {
                // dou_user.sex 为 0/1，导出为可读文案
                $value = $value ? lang('user_man') : lang('user_woman');
            }
            $line[] = $value;
        }

        return $line;
    }
}
