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

namespace Dou\Front\Controller\Email;

use Dou\Core\Foundation\Api\ApiCodes;
use Dou\Core\Foundation\Exception\DomainException;
use Dou\Core\Support\Check;
use Dou\Core\Web\Http\ApiResponse;
use Dou\Core\Web\Http\Request;
use Dou\Core\Web\Http\Response;
use Dou\Front\Controller\BaseController;
use Dou\Front\Service\Email\EmailService;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 前台邮件订阅（Ajax JSON，POST route=email）
 */
class EmailController extends BaseController
{
    /** @var EmailService */
    private $emailService;

    /**
     * @param EmailService $emailService
     */
    public function __construct(EmailService $emailService)
    {
        $this->emailService = $emailService;
    }

    /**
     * 无独立展示页：访问模块根时回首页。
     *
     * @return Response
     */
    public function index()
    {
        return redirect(HOME_URL);
    }

    /**
     * 邮件订阅提交（POST email）
     *
     * @param Request $request
     * @return void
     */
    public function store(Request $request)
    {
        $email = trim((string) $request->post('email', ''));
        if (!Check::email($email)) {
            ApiResponse::throwError(ApiCodes::INVALID_PARAMS, lang('email_cue'), array(), 422);
        }

        $ip = $request->ip();
        $addTime = date('Y-m-d H:i:s');
        $userId = (int) (auth('front') ? auth('front')->id() : 0);
        $message = '';

        try {
            $message = $this->emailService->subscribe($email, $userId, $ip, $addTime);
        } catch (DomainException $e) {
            ApiResponse::throwError(ApiCodes::BUSINESS_RULE_VIOLATION, $e->getMessage(), array(), 422);
        }

        ApiResponse::throwSuccess(array(), $message);
    }
}
