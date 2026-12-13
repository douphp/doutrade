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

namespace Dou\Admin\Request\Plugin;

use Dou\Core\Web\Http\FormRequest;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 后台插件表单请求（store / update 场景）。
 *
 * 字段白名单与校验规则定义于此；持久化字段与 {@see \Dou\Admin\Model\Plugin\Plugin::$fillable} 对齐。
 * slug 规则与后台路由 key 保持一致（字母开头，仅字母/数字/下划线/连字符，最长 30）。
 */
class PluginFormRequest extends FormRequest
{
    /**
     * @return array
     */
    public function rules()
    {
        return array(
            'slug' => 'required|regex:/^[A-Za-z][A-Za-z0-9_-]{0,29}$/',
            'name' => 'required|max:120',
            'description' => 'max:255',
            'plugin_group' => '',
            'allow_client' => '',
            'config' => 'array',
        );
    }
}
