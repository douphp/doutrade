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

namespace Dou\Front\Request\User;

use Dou\Front\Request\BaseFormRequest;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 忘记密码流程提交（route=user/password_reset_post）。
 *
 * 流程分两段：`act=default` 提交账号（username 必填），`act=password`
 * 提交新密码（password|confirmed）；验证码、账号存在性等业务校验留 controller。
 */
class PasswordResetPostFormRequest extends BaseFormRequest
{
    /**
     * @return array
     */
    public function rules()
    {
        $data = $this->validationData();
        $act = isset($data['act']) ? (string) $data['act'] : 'default';

        if ($act === 'password') {
            return array(
                'password' => 'required|password|confirmed',
                'password_confirm' => '',
            );
        }

        return array(
            'username' => 'required',
            'captcha' => '',
        );
    }
}
