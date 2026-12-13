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

namespace Dou\Api\Controller\Point;

use Dou\Api\Controller\BaseController;
use Dou\Core\Service\User\UserStatsService;
use Dou\Core\Web\Http\ApiResponse;
use Dou\Core\Web\Http\Request;
use Dou\Core\Web\Http\Response;
use Dou\Front\Service\Point\PointService;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 小程序积分会员中心控制器（?route=point/user）
 */
class UserController extends BaseController
{
    /** @var PointService */
    private $pointService;

    /** @var UserStatsService */
    private $userStats;

    /**
     * @param PointService $pointService
     * @param UserStatsService $userStats
     */
    public function __construct(PointService $pointService, UserStatsService $userStats)
    {
        $this->pointService = $pointService;
        $this->userStats = $userStats;
    }

    /**
     * @param Request $request
     * @return Response
     */
    public function index(Request $request)
    {
        $userId = auth('api')->id();
        $result = $this->pointService->buildPointLogListData($userId, $request->integer('page', 1), route('point.user'));
        return ApiResponse::success(array(
            'title' => lang('point_log'),
            'log_list' => isset($result['point_log_list']) ? (array) $result['point_log_list'] : array(),
            'total' => $this->userStats->totalPoint($userId),
            'pager' => isset($result['pager']) ? $result['pager'] : array(),
        ));
    }
}
