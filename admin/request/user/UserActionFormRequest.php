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

namespace Dou\Admin\Request\User;

use Dou\Core\Web\Http\FormRequest;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 后台会员批量操作请求校验（route=user/action）。
 *
 * 支持 del_all / excel / excel_all 三种动作；excel_all 允许 checkbox 为空。
 */
class UserActionFormRequest extends FormRequest
{
    /**
     * 输入规则（请求层）：
     * - action 必填，限定为 del_all/excel/excel_all；
     * - checkbox 可选数组，excel_all 时无需勾选条目。
     *
     * @return array
     */
    public function rules()
    {
        return array(
            'action' => 'required|in:del_all,excel,excel_all',
            'checkbox' => 'array',
        );
    }
}
