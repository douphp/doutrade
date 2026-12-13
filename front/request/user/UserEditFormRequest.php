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

use Dou\Front\Controller\Asset\LangController;
use Dou\Front\Request\BaseFormRequest;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 个人资料保存（route=user/edit_post）。
 *
 * 仅校验基础字段非法字符与必填；昵称唯一性、头像上传等业务规则由 controller / ProfileService 处理。
 */
class UserEditFormRequest extends BaseFormRequest
{
    /**
     * @return array
     */
    public function rules()
    {
        $rules = array(
            'nickname' => 'required|illegal_char',
            'phone' => 'required|illegal_char',
            'first_name' => 'illegal_char',
            'last_name' => 'illegal_char',
            'country' => 'illegal_char',
            'province' => 'illegal_char',
            'city' => 'illegal_char',
            'district' => 'illegal_char',
            'address' => 'illegal_char',
            'postcode' => 'illegal_char',
            'sex' => 'in:0,1',
        );

        // 英文模板只渲染 first_name/last_name，不渲染 contact；必须按有效语言切换必填项
        if (LangController::currentPack() === 'en_us') {
            $rules['first_name'] = 'required|illegal_char';
            $rules['last_name'] = 'required|illegal_char';
            $rules['contact'] = 'illegal_char';
        } else {
            $rules['contact'] = 'required|illegal_char';
        }

        return $rules;
    }
}
