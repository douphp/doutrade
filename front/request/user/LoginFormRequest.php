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
 * 账号密码登录提交（route=user/login_post）。
 *
 * 用户名同时支持邮箱与手机号两种形态，FormRequest 只校验是否填写；
 * 字段类型（email|mobile）与 IP 限流、账号锁定等业务规则由
 * LoginService::validateLoginCredentials 处理。captcha session 比对留在 controller。
 */
class LoginFormRequest extends BaseFormRequest
{
    /**
     * @return array
     */
    public function rules()
    {
        return array(
            'username' => 'required',
            'password' => 'required',
            'remember' => 'boolean',
            'captcha' => '',
        );
    }
}
