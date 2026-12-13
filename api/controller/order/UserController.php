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

namespace Dou\Api\Controller\Order;

use Dou\Api\Controller\BaseController;
use Dou\Core\Domain\Order\OrderStatus;
use Dou\Core\Foundation\Exception\DomainException;
use Dou\Core\Foundation\Extension\Module;
use Dou\Core\Web\Http\ApiResponse;
use Dou\Core\Web\Http\Request;
use Dou\Core\Web\Http\Response;
use Dou\Front\Service\Order\UserService;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 小程序「我的订单」子控制器（route=order/user/*）
 */
class UserController extends BaseController
{
    /** @var UserService */
    private $userService;

    /**
     * @param UserService $userService 我的订单视图业务
     */
    public function __construct(UserService $userService)
    {
        $this->userService = $userService;
    }

    /**
     * 我的订单列表（route=order/user）
     *
     * @param Request $request
     * @return Response
     */
    public function index(Request $request)
    {
        if (!Module::has('order')) {
            return ApiResponse::success(array(
                'title' => lang('order_my'),
                'order_list' => array(),
                'status_list' => array(),
                'payment' => plugin()->defaultPaymentSlug(),
            ));
        }

        $page = $request->integer('page', 1);
        $status = (string) $request->input('status', 'all');
        if ($status !== 'all' && !OrderStatus::isValid($status)) {
            $status = 'all';
        }
        $result = $this->userService->buildOrderListData(
            auth('api')->id(),
            $page,
            '',
            $status
        );

        return ApiResponse::success(array(
            'title' => lang('order_my'),
            'order_list' => $result['list'],
            'status_list' => $result['status_list'],
            'payment' => plugin()->defaultPaymentSlug(),
        ));
    }

    /**
     * 订单详情（route=order/user/show）
     *
     * @param Request $request
     * @return Response
     */
    public function show(Request $request)
    {
        if (!Module::has('order')) {
            return ApiResponse::success(array(
                'title' => lang('order_show'),
                'order' => array(),
                'payment' => plugin()->defaultPaymentSlug(),
            ));
        }

        $orderSn = $request->digits('order_sn');
        $order = $this->userService->buildOrderShowData(auth('api')->id(), $orderSn);

        return ApiResponse::success(array(
            'title' => lang('order_show'),
            'order' => $order ? $order : array(),
            // 付款按钮显示
            'payment' => plugin()->defaultPaymentSlug($order ? currency()->contextForOrder($order)['code'] : ''),
        ));
    }

    /**
     * 取消订单（route=order/user/cancel）
     *
     * @param Request $request
     * @return Response
     */
    public function cancel(Request $request)
    {
        if (!Module::has('order')) {
            return ApiResponse::success(array('ok' => false));
        }

        $orderSn = $request->digits('order_sn');
        $result = $this->userService->cancelOrder(auth('api')->id(), $orderSn);
        if (!$result['ok']) {
            throw new DomainException(lang('order_cancel_wrong'));
        }

        return ApiResponse::success(array(
            'ok' => true,
            'refund_amount' => isset($result['refund_amount']) ? $result['refund_amount'] : 0.0,
            'refund_amount_format' => isset($result['refund_amount_format']) ? $result['refund_amount_format'] : '',
        ));
    }
}
