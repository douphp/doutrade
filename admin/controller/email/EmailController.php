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

namespace Dou\Admin\Controller\Email;

use Dou\Admin\Controller\BaseController;
use Dou\Admin\Service\Email\EmailService;
use Dou\Core\Facade\Session;
use Dou\Core\Support\Check;
use Dou\Core\Web\Http\Request;
use Dou\Core\Web\Http\Response;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 后台订阅邮箱控制器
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
     * @param Request $request
     * @return Response
     */
    public function index(Request $request)
    {
        $page = $request->integer('page', 1);
        Session::set('page', $page);
        $list = $this->emailService->buildEmailListData($page);
        return $this->view('email.htm', [
            'ur_here' => lang('email'),
            'rec' => 'default',
            'email_list' => $list['email_list'],
            'pager' => $list['pager'],
        ]);
    }

    /**
     * @param Request $request
     * @return void
     */
    public function check(Request $request)
    {
        $id = $request->integer('id', 0);
        $sessionPage = Session::get('page', 1);
        $page = Check::number($sessionPage) ? $sessionPage : 1;
        $this->emailService->markCheckedAndRedirect($id, $page);
    }

    /**
     * @param Request $request
     * @return Response
     */
    public function delAll(Request $request)
    {
        $checkbox = $request->input('checkbox', array());
        $checkbox = is_array($checkbox) ? $checkbox : array();
        $this->emailService->deleteSelected($checkbox);
        return redirect(route('admin.email'))->with('success', lang('del_succes'));
    }
}
