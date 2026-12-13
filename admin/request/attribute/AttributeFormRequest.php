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

namespace Dou\Admin\Request\Attribute;

use Dou\Core\Web\Http\FormRequest;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 属性表单请求（按场景复用）。
 */
class AttributeFormRequest extends FormRequest
{
    /**
     * 更新场景补齐 att_id 入校验数据。
     *
     * @return array
     */
    protected function validationData()
    {
        $data = parent::validationData();

        if ($this->scene === 'update' && !isset($data['att_id']) && request()) {
            $data['att_id'] = request()->integer('att_id', 0);
        }

        return $data;
    }

    /**
     * @return array
     */
    public function rules()
    {
        $rules = array(
            'category_id' => 'integer',
            'name' => 'required|max:150',
            'type' => 'required|in:text,image',
            'sort' => 'integer',
        );

        if ($this->scene === 'update') {
            $rules['att_id'] = 'required|integer|min_value:1';
        }

        return $rules;
    }
}
