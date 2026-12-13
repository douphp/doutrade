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

namespace Dou\Front\Controller\User;

use Dou\Core\Facade\DB;
use Dou\Core\Facade\Session;
use Dou\Core\Foundation\Configuration\Config;
use Dou\Core\Foundation\Exception\DomainException;
use Dou\Core\Infra\Security\Captcha;
use Dou\Core\Service\User\UserAuthService;
use Dou\Core\Support\Check;
use Dou\Core\Web\Http\Request;
use Dou\Core\Web\Http\Response;
use Dou\Front\Controller\BaseController;
use Dou\Front\Service\Nav\NavigationBuilder;
use Dou\Front\Service\Seo\BreadcrumbBuilder;
use Dou\Front\Service\Seo\SeoResolver;
use Dou\Front\Service\User\PasswordResetService;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 会员验证码核验 / 改手机 / 改邮箱子控制器（route=user/verify/...）
 *
 * URL 映射（由 FrontResolver 子控制器探测自动解析，无需硬编码）：
 *   route=user/verify/verification       → verification()       验证码核验页
 *   route=user/verify/verification_post  → verificationPost()   验证码核验提交
 *   route=user/verify/mobile           → mobile()           修改手机号表单
 *   route=user/verify/mobile_post      → mobilePost()       修改手机号提交
 *   route=user/verify/email              → email()              修改邮箱表单
 *   route=user/verify/email_post         → emailPost()          修改邮箱提交
 */
class VerificationController extends BaseController
{
    /** @var Captcha */
    private $captcha;

    /** @var NavigationBuilder */
    private $nav;

    /** @var BreadcrumbBuilder */
    private $breadcrumb;

    /** @var SeoResolver */
    private $seo;

    /**
     * @param Captcha $captcha
     * @param NavigationBuilder $nav
     * @param BreadcrumbBuilder $breadcrumb
     * @param SeoResolver $seo
     */
    public function __construct(
        Captcha $captcha,
        NavigationBuilder $nav,
        BreadcrumbBuilder $breadcrumb,
        SeoResolver $seo
    ) {
        $this->captcha = $captcha;

        $this->nav = $nav;
        $this->breadcrumb = $breadcrumb;
        $this->seo = $seo;
    }

    /**
     * 验证码核验页（route=user/verify/verification）
     *
     * @param Request $request
     * @return Response
     */
    public function verification(Request $request)
    {
        $type = $request->rec('type', 'sms') === 'sms' ? 'sms' : 'email';
        $purpose = (string) Session::get('verification_purpose');
        $authUser = auth('front')->user();
        $next = Session::get('verification_next_url');
        if ($purpose === 'password_reset' && $next) {
            $account = (string) Session::get('action_account');
            if ($account === '') {
                return redirect(route('user.password_reset'));
            }
            $type = Check::email($account) ? 'email' : 'sms';
            $checkAccount = $type === 'email' ? substr($account, 0, 1) . '***' . substr($account, strpos($account, '@'))
                : substr($account, 0, 3) . '****' . substr($account, -4);
            $userInfo = array($type === 'email' ? 'email' : 'mobile' => $checkAccount);
        } elseif ($purpose === 'account_change' && $next && !empty($authUser['account'])) {
            $checkAccount = $authUser['account'];
            $userInfo = DB::table('user')->where('id', (int) auth('front')->id())->find();
            $field = $type === 'sms' ? 'mobile' : 'email';
            Session::set('check_account', isset($userInfo[$field]) ? $userInfo[$field] : '');
        } else {
            return redirect(ROOT_URL);
        }

        $ver = array(
            'value' => $type,
            'sms' => route('user.verify.verification', [], ['query' => ['type' => 'sms']]),
            'email' => route('user.verify.verification', [], ['query' => ['type' => 'email']]),
        );

        if ($type === 'sms' && empty($userInfo['mobile'])) {
            return redirect($ver['email']);
        }

        $urHere = $this->breadcrumb->build('user', 'user_verification');

        return $this->view('user_passport.dwt', [
            // 页面头信息
            'page_title' => $this->seo->pageTitle('user', 'user_verification'),

            // 页面骨架
            'rec' => 'verification',
            'code_head' => Config::get('site.code_head', ''),
            'ur_here' => $urHere,
            'breadcrumb' => $this->breadcrumb->schema($urHere),

            // 数据
            'captcha_token' => $this->captcha->tokenSet($purpose),
            'verification_purpose' => $purpose,
            'ver' => $ver,
            'verification_check_cue' => preg_replace('/d%/Ums', $checkAccount, lang('verification_check_cue')),
            'user_info' => isset($userInfo) ? $userInfo : null,
        ]);
    }

    /**
     * 验证码核验提交（route=user/verify/verification_post）
     *
     * @param Request $request
     * @return Response
     */
    public function verificationPost(Request $request)
    {
        $purpose = (string) Session::get('verification_purpose');
        $next = Session::get('verification_next_url');
        if (!$next || !in_array($purpose, array('password_reset', 'account_change'), true)) {
            return redirect(ROOT_URL);
        }
        $account = (string) Session::get($purpose === 'password_reset' ? 'action_account' : 'check_account');
        $type = Check::email($account) ? 'email' : 'sms';
        $error = $this->captcha->consumeCode($purpose, $type, $account, (string) $request->post('verification', ''));
        if ($error !== '') {
            throw new DomainException(lang($error), route('user.verify.verification', array(), array('query' => array('type' => $type))));
        }
        if ($purpose === 'password_reset') {
            $grant = (new PasswordResetService())->authorizeCode($account, (string) Session::get('password_reset_version'));
            if ($grant === null) {
                throw new DomainException(lang('verification_wrong'), route('user.password_reset'));
            }
            Session::set('password_reset_verified', $grant);
            Session::del('password_reset_version');
        } else {
            $userId = (int) auth('front')->id();
            if ($userId <= 0) {
                return redirect(route('user.login'));
            }
            Session::set('account_change_verified', array('user_id' => $userId, 'account' => $account, 'at' => time()));
        }
        Session::del('verification_purpose');

        return redirect($next);
    }

    /**
     * 修改手机号表单（route=user/verify/mobile）
     *
     * @return Response
     */
    public function mobile()
    {
        Session::set('verification_next_url', route('user.verify.mobile'));
        Session::set('verification_purpose', 'account_change');
        Session::del('password_reset_verified');
        $checkAccount = (string) Session::get('check_account');
        $accountChangeFlag = Session::arr('account_change_verified');
        if (!$this->isValidAccountChangeFlag($accountChangeFlag, (int) auth('front')->id(), $checkAccount)) {
            return redirect(route('user.verify.verification'));
        }

        $urHere = $this->breadcrumb->build('user', 'user_modify_mobile');

        return $this->view('user_passport.dwt', [
            // 页面头信息
            'page_title' => $this->seo->pageTitle('user', 'user_modify_mobile'),

            // 页面骨架
            'rec' => 'mobile',
            'code_head' => Config::get('site.code_head', ''),
            'ur_here' => $urHere,
            'breadcrumb' => $this->breadcrumb->schema($urHere),

            // 数据
            'captcha_token' => $this->captcha->tokenSet('change_mobile'),
        ]);
    }

    /**
     * 修改手机号提交（route=user/verify/mobile_post）
     *
     * @param Request $request
     * @return Response
     */
    public function mobilePost(Request $request)
    {
        Session::set('verification_next_url', route('user.verify.mobile'));
        $checkAccount = (string) Session::get('check_account');
        $accountChangeFlag = Session::arr('account_change_verified');
        if (!$this->isValidAccountChangeFlag($accountChangeFlag, (int) auth('front')->id(), $checkAccount)) {
            Session::set('verification_purpose', 'account_change');
            return redirect(route('user.verify.verification'));
        }

        $request->validate(
            array('mobile' => 'required|phone')
        );

        $error = $this->captcha->consumeCode('change_mobile', 'sms', (string) $request->post('mobile'), (string) $request->post('verification', ''));
        if ($error !== '') {
            throw new DomainException(lang($error));
        } else {
            $userId = (int) auth('front')->id();
            $newMobile = (string) $request->post('mobile');
            $exists = DB::table('user')->where('mobile', $newMobile)->where('id', '<>', $userId)->value('id');
            if ($exists) {
                throw new DomainException(lang('user_mobile_exist'), route('user.verify.mobile'));
            }

            $updated = DB::table('user')->where('id', $userId)->data(array('mobile' => $newMobile, 'reset_token' => '', 'reset_token_expires_at' => null))->update();
            if ($updated === false) {
                throw new DomainException(lang('operation_failed', '操作失败，请重试'));
            }
            $authService = new UserAuthService();
            $authService->revokeAllSessions($userId);
            $authService->deleteCookie(DOU_TOKEN);
            Session::clear();
            return redirect(route('user.login'));
        }
    }

    /**
     * 修改邮箱表单（route=user/verify/email）
     *
     * @return Response
     */
    public function email()
    {
        Session::set('verification_next_url', route('user.verify.email'));
        Session::set('verification_purpose', 'account_change');
        Session::del('password_reset_verified');
        $checkAccount = (string) Session::get('check_account');
        $accountChangeFlag = Session::arr('account_change_verified');
        if (!$this->isValidAccountChangeFlag($accountChangeFlag, (int) auth('front')->id(), $checkAccount)) {
            return redirect(route('user.verify.verification'));
        }

        $urHere = $this->breadcrumb->build('user', 'user_modify_email');

        return $this->view('user_passport.dwt', [
            // 页面头信息
            'page_title' => $this->seo->pageTitle('user', 'user_modify_email'),

            // 页面骨架
            'rec' => 'email',
            'code_head' => Config::get('site.code_head', ''),
            'ur_here' => $urHere,
            'breadcrumb' => $this->breadcrumb->schema($urHere),

            // 数据
            'captcha_token' => $this->captcha->tokenSet('change_email'),
        ]);
    }

    /**
     * 修改邮箱提交（route=user/verify/email_post）
     *
     * @param Request $request
     * @return Response
     */
    public function emailPost(Request $request)
    {
        Session::set('verification_next_url', route('user.verify.email'));
        $checkAccount = (string) Session::get('check_account');
        $accountChangeFlag = Session::arr('account_change_verified');
        if (!$this->isValidAccountChangeFlag($accountChangeFlag, (int) auth('front')->id(), $checkAccount)) {
            Session::set('verification_purpose', 'account_change');
            return redirect(route('user.verify.verification'));
        }

        $request->validate(
            array('email' => 'required|email')
        );

        $error = $this->captcha->consumeCode('change_email', 'email', (string) $request->post('email'), (string) $request->post('verification', ''));
        if ($error !== '') {
            throw new DomainException(lang($error));
        } else {
            $userId = (int) auth('front')->id();
            $newEmail = (string) $request->post('email');
            $exists = DB::table('user')->where('email', $newEmail)->where('id', '<>', $userId)->value('id');
            if ($exists) {
                throw new DomainException(lang('user_email_exist'), route('user.verify.email'));
            }

            $updated = DB::table('user')->where('id', $userId)->data(array('email' => $newEmail, 'reset_token' => '', 'reset_token_expires_at' => null))->update();
            if ($updated === false) {
                throw new DomainException(lang('operation_failed', '操作失败，请重试'));
            }
            $authService = new UserAuthService();
            $authService->revokeAllSessions($userId);
            $authService->deleteCookie(DOU_TOKEN);
            Session::clear();
            return redirect(route('user.login'));
        }
    }

    /**
     * 校验换绑手机/邮箱前的“当前账号已验证”一次性标记。
     *
     * @param mixed $flag
     * @param int $userId
     * @param string $account
     * @return bool
     */
    private function isValidAccountChangeFlag($flag, $userId, $account)
    {
        if (!is_array($flag)) {
            return false;
        }
        $flagUserId = isset($flag['user_id']) ? (int) $flag['user_id'] : 0;
        $flagAccount = isset($flag['account']) ? trim((string) $flag['account']) : '';
        $at = isset($flag['at']) ? (int) $flag['at'] : 0;

        return $flagUserId > 0
            && $flagUserId === (int) $userId
            && (string) $account !== ''
            && $flagAccount === (string) $account
            && $at > 0
            && (time() - $at) <= 600;
    }

    /**
     * 构建公共布局变量
     *
     * @return array
     */
    protected function layoutVars()
    {
        return array(
            'post' => array(
                'mobile' => '',
                'email' => '',
            ),
            'keywords' => $this->seo->keywords(),
            'description' => $this->seo->description(),
            'nav_top_list' => $this->nav->top(),
            'nav_middle_list' => $this->nav->middle(),
            'nav_bottom_list' => $this->nav->bottom(),
            'link_user_center' => $this->buildLinkUserCenter('user'),
            'if_connect_plugin' => plugin()->hasConnect(),
        );
    }
}
