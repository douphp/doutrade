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

namespace Dou\Api\Controller\Aftersale;

use Dou\Api\Controller\BaseController;
use Dou\Core\Domain\Aftersale\AftersaleStatus;
use Dou\Core\Foundation\Api\ApiCodes;
use Dou\Core\Foundation\Extension\Module;
use Dou\Core\Service\Work\WorkService;
use Dou\Core\Web\Http\ApiResponse;
use Dou\Core\Web\Http\Request;
use Dou\Core\Web\Http\Response;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * API 售后服务控制器 - 工作人员侧（route=aftersale/work/...）
 * 复用 front AftersaleService 的 work 侧方法
 */
class WorkController extends BaseController
{
    /** @var WorkService */
    private $workService;

    /**
     * @param WorkService $workService
     */
    public function __construct(WorkService $workService)
    {
        $this->workService = $workService;
    }

    /**
     * 工作人员权限检查（公共逻辑），并按需解析 aftersale 模块
     *
     * @return \Dou\Front\Service\Aftersale\AftersaleService 正常返回服务实例；无权限或 aftersale 未启用时抛 HttpResponseException 短路
     */
    private function checkPermission()
    {
        $userId = auth('api')->id();
        if (!$this->workService->checkPermission('aftersale', $userId)) {
            ApiResponse::throwError(ApiCodes::FORBIDDEN, lang('work_no_permission'), array(), 403);
        }
        $aftersaleService = Module::make('aftersale');
        if (!$aftersaleService) {
            ApiResponse::throwError(ApiCodes::FORBIDDEN, lang('work_no_permission'), array(), 403);
        }
        return $aftersaleService;
    }

    /**
     * 工作人员售后列表
     *
     * @param Request $request
     * @return Response
     */
    public function index(Request $request)
    {
        $aftersaleService = $this->checkPermission();

        $status = (string) $request->input('status', 'all');
        if ($status !== 'all' && !AftersaleStatus::isValid($status)) {
            $status = 'all';
        }
        $page = $request->integer('page', 1);
        $result = $aftersaleService->buildAftersaleWorkListData($status, $page);

        return ApiResponse::success(array(
            'title' => lang('aftersale_list'),
            'aftersale_list' => $result['list'],
            'status_list' => $result['status_list'],
            'pager' => $result['pager'],
        ));
    }

    /**
     * 工作人员售后单详情（GET aftersale/work/{id}）
     *
     * @param Request $request
     * @return Response
     */
    public function show(Request $request)
    {
        $aftersaleService = $this->checkPermission();

        $aftersaleId = $request->integer('id', 0);
        $aftersale = $aftersaleService->buildAftersaleWorkShowData($aftersaleId);
        if ($aftersale === null) {
            return ApiResponse::error(ApiCodes::NOT_FOUND, lang('page_wrong'), array(), 404);
        }

        return ApiResponse::success(array(
            'title' => lang('aftersale_detail'),
            'aftersale' => $aftersale,
        ));
    }

    /**
     * 工作人员处理售后单（Ajax）
     *
     * @param Request $request
     * @return Response
     */
    public function handle(Request $request)
    {
        $aftersaleService = $this->checkPermission();

        $aftersaleId = $request->integer('id', 0);
        $error = $aftersaleService->handleAftersaleWorkOrder(
            $aftersaleId,
            (string) $request->post('action', 'approve'),
            $request->price('aftersale_money'),
            trim((string) $request->post('handle_record', '')),
            (string) $request->post('refund_sn', ''),
            (int) auth('api')->id(),
            (string) $request->ip()
        );

        return $error === '' ? ApiResponse::success(array(), lang('success'))
            : ApiResponse::error(ApiCodes::BUSINESS_RULE_VIOLATION, lang($error), array(), 422);
    }
}
