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
use Dou\Core\Service\User\UserPasswordService;
use Dou\Core\Support\Check;
use Dou\Core\Support\Honeypot;
use Dou\Core\Web\Http\Request;
use Dou\Core\Web\Http\Response;
use Dou\Front\Controller\BaseController;
use Dou\Front\Request\User\LoginFormRequest;
use Dou\Front\Request\User\LoginPhoneFormRequest;
use Dou\Front\Request\User\PasswordResetPostFormRequest;
use Dou\Front\Request\User\RegisterFormRequest;
use Dou\Front\Service\Nav\NavigationBuilder;
use Dou\Front\Service\Seo\BreadcrumbBuilder;
use Dou\Front\Service\Seo\SeoResolver;
use Dou\Front\Service\User\LoginService;
use Dou\Front\Service\User\PasswordResetService;
use Dou\Front\Service\User\RegistrationService;
use Dou\Front\Service\User\UserCenterPresenter;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 会员登录 / 注册 / 找回密码 / 退出子控制器（route=user/...）
 *
 * URL 映射（由 front/route/user.php 子控制器 group 声明，sub='auth'）：
 *   route=user/register             → register()           注册表单
 *   route=user/register_post        → registerPost()       注册提交
 *   route=user/login                → login()              账号密码登录表单
 *   route=user/login_post           → loginPost()          账号密码登录提交
 *   route=user/login_phone          → loginPhone()         手机验证码登录表单
 *   route=user/login_phone_post     → loginPhonePost()     手机验证码登录提交
 *   route=user/password_reset       → passwordReset()      找回密码流程
 *   route=user/password_reset_post  → passwordResetPost()  找回密码流程提交
 *   route=user/logout               → logout()             退出登录
 */
class AuthController extends BaseController
{
    /** @var RegistrationService */
    private $registrationService;

    /** @var LoginService */
    private $loginService;

    /** @var UserCenterPresenter */
    private $userCenterPresenter;

    /** @var Captcha */
    private $captcha;

    /** @var NavigationBuilder */
    private $nav;

    /** @var BreadcrumbBuilder */
    private $breadcrumb;

    /** @var SeoResolver */
    private $seo;

    /**
     * @param RegistrationService $registrationService
     * @param LoginService $loginService
     * @param UserCenterPresenter $userCenterPresenter
     * @param Captcha $captcha
     * @param NavigationBuilder $nav
     * @param BreadcrumbBuilder $breadcrumb
     * @param SeoResolver $seo
     */
    public function __construct(
        RegistrationService $registrationService,
        LoginService $loginService,
        UserCenterPresenter $userCenterPresenter,
        Captcha $captcha,
        NavigationBuilder $nav,
        BreadcrumbBuilder $breadcrumb,
        SeoResolver $seo
    ) {
        $this->registrationService = $registrationService;
        $this->loginService = $loginService;
        $this->userCenterPresenter = $userCenterPresenter;
        $this->captcha = $captcha;

        $this->nav = $nav;
        $this->breadcrumb = $breadcrumb;
        $this->seo = $seo;
    }

    /**
     * 注册表单（route=user/register）
     *
     * @param Request $request
     * @return Response
     */
    public function register(Request $request)
    {
        $redirect = $this->redirectIfLoggedIn($request);
        if ($redirect) {
            return $redirect;
        }

        if ($this->registrationService->ensureAgreementPageExists()) {
            return redirect(route('user.register'));
        }

        $userSn = $request->integer('user_sn', 0);
        if ($userSn > 0) {
            Session::set('promotion_user_sn', $userSn);
        }

        $urHere = $this->breadcrumb->build('user', 'user_register');

        return $this->view('user_passport.dwt', [
            // 页面头信息
            'page_title' => $this->seo->pageTitle('user', 'user_register'),

            // 页面骨架
            'rec' => 'register',
            'code_head' => Config::get('site.code_head', ''),
            'ur_here' => $urHere,
            'breadcrumb' => $this->breadcrumb->schema($urHere),

            // 数据
            'token' => csrf()->generate('user_register'),
            'captcha_token' => $this->captcha->tokenSet('register'),
            'head' => lang('user_register'),
            'sns_token' => $request->digits('sns_token'),
            'user_register_cue_0' => preg_replace('/d%/Ums', (Config::get('param.login_mode') === 'mobile' ? lang('user_mobile') : lang('user_email')), lang('user_register_cue_0')),
        ]);
    }

    /**
     * 注册提交（route=user/register_post）
     *
     * @param RegisterFormRequest $formRequest
     * @param Request $request
     * @return Response
     */
    public function registerPost(RegisterFormRequest $formRequest, Request $request)
    {
        $redirect = $this->redirectIfLoggedIn($request);
        if ($redirect) {
            return $redirect;
        }

        $formRequest->validated();

        if (Honeypot::isFilled($request->post(Honeypot::FIELD_NAME, ''))
            || Honeypot::failsTiming($request->post(Honeypot::TIMESTAMP_FIELD, ''), time(), Honeypot::MIN_SECONDS, Honeypot::MAX_SECONDS)
        ) {
            throw new DomainException(lang('illegal'), route('user.register'));
        }

        $post = $request->post();
        // 注册模式必须与 RegisterFormRequest / 模板保持同一信源，禁止用请求是否带 email 推断
        $useEmailMode = Config::get('param.login_mode') !== 'mobile';
        $field = $useEmailMode ? 'email' : 'mobile';

        $checkVerification = $useEmailMode
            ? (bool) Config::get('site.mail_username', '')
            : (bool) Config::get('param.sms_accessKeyId');

        // 验证码必须放在 FormRequest 校验之后做 session 比对：发码时机、过期判定与 captcha session 强耦合
        if ($checkVerification) {
            $verificationInput = isset($post['verification']) ? (string) $post['verification'] : '';
            $accountInput = isset($post[$field]) ? (string) $post[$field] : '';
            $error = $this->captcha->consumeCode('register', $useEmailMode ? 'email' : 'sms', $accountInput, $verificationInput);
            if ($error !== '') {
                $message = lang($error);
                throw new DomainException($message, '', '', '', array('verification' => $message));
            }
        }

        // 推广分销：候选 user_sn 由 register / loginPhone GET 写入 Session，统一由 helper 解析
        $lineage = user()->resolvePromotionLineage(Session::get('promotion_user_sn'));

        $account = ($field === 'email') ? (isset($post['email']) ? $post['email'] : '') : (isset($post['mobile']) ? $post['mobile'] : '');
        $phone = ($field === 'mobile') ? $account : '';
        $insertData = $this->registrationService->buildRegisterInsertData(
            $field,
            $account,
            isset($post['password']) ? $post['password'] : '',
            $lineage['direct_user_id'],
            $lineage['indirect_user_id'],
            $phone
        );

        // SNS 账号绑定（登录后关联）
        $snsToken = $request->digits('sns_token');
        $snsSessionMap = Session::arr('sns');
        $snsData = ($snsToken !== '' && isset($snsSessionMap[$snsToken]) && is_array($snsSessionMap[$snsToken]))
            ? $snsSessionMap[$snsToken]
            : null;

        $result = $this->registrationService->createUser($insertData, $field, $snsData);
        if (!$result['ok']) {
            throw new DomainException($result['error'], route('user'));
        }

        // 登记分销关系树（直推及其上级链，无限级；返利仍硬封顶 2 级）
        user()->recordPromotionRelation((int) $result['user']['id'], (int) $lineage['direct_user_id']);

        // 推广关系候选已落入新会员，清空 Session 候选位防止陈旧值影响后续注册/绑定
        Session::del('promotion_user_sn');

        auth('front')->login($result['user']);
        return $this->respond($request, route('user'), array(), lang('user_insert_success'));
    }

    /**
     * 账号密码登录表单（route=user/login）
     *
     * @param Request $request
     * @return Response
     */
    public function login(Request $request)
    {
        $redirect = $this->redirectIfLoggedIn($request);
        if ($redirect) {
            return $redirect;
        }

        // 推广分销：登录页若引导到注册或随后触发自动建号，需保留 URL 上的 user_sn 至 Session
        $userSn = $request->integer('user_sn', 0);
        if ($userSn > 0) {
            Session::set('promotion_user_sn', $userSn);
        }

        $sns = $request->rec('sns');
        if ($sns) {
            return redirect(ROOT_URL . 'index.php?route=plugin/' . $sns . '/start');
        }

        $returnUrl = $request->input('return_url') ? $request->input('return_url') : (isset($_SERVER['HTTP_REFERER']) ? urlencode($_SERVER['HTTP_REFERER']) : HOME_URL);
        $returnUrl = $this->safeReturnUrl($returnUrl, HOME_URL);

        $urHere = $this->breadcrumb->build('user', 'user_login');

        return $this->view('user_passport.dwt', [
            // 页面头信息
            'page_title' => $this->seo->pageTitle('user', 'user_login'),

            // 页面骨架
            'rec' => 'login',
            'code_head' => Config::get('site.code_head', ''),
            'ur_here' => $urHere,
            'breadcrumb' => $this->breadcrumb->schema($urHere),

            // 数据
            'token' => csrf()->generate('user_login'),
            'head' => lang('user_login'),
            'return_url' => $returnUrl,
            'sns_token' => $request->digits('sns_token'),
            'connect_plugin_list' => $this->userCenterPresenter->buildConnectPluginList(),
            'login_phone_url' => route('user.login_phone', [], ['query' => ['return_url' => $returnUrl]]),
        ]);
    }

    /**
     * 账号密码登录提交（route=user/login_post）
     *
     * @param LoginFormRequest $formRequest
     * @param Request $request
     * @return Response
     */
    public function loginPost(LoginFormRequest $formRequest, Request $request)
    {
        $redirect = $this->redirectIfLoggedIn($request);
        if ($redirect) {
            return $redirect;
        }

        $formRequest->validated();

        $errors = array();

        if (Honeypot::isFilled($request->post(Honeypot::FIELD_NAME, ''))
            || Honeypot::failsTiming($request->post(Honeypot::TIMESTAMP_FIELD, ''), time(), 0, Honeypot::MAX_SECONDS)
        ) {
            throw new DomainException(lang('illegal'), route('user.login'));
        }

        if (Config::get('site.captcha', false)) {
            $captchaValue = $request->captcha('captcha');
            if (!$this->captcha->verify($captchaValue)) {
                $message = lang('captcha_wrong');
                throw new DomainException($message, '', '', '', array('captcha' => $message));
            }
        }

        $username = (string) $request->input('username', '');
        // 密码不做 trim：注册/重置按原文入库，登录必须使用同一原文
        $password = (string) $request->post('password', '');
        $remember = (bool) $request->post('remember');

        // 凭据验证（业务层）：仅校验，不写登录态。
        $result = $this->loginService->validateLoginCredentials($username, $password, (string) $request->ip());
        if (!empty($result['errors'])) {
            $errors = array_merge($errors, $result['errors']);
        }

        if (!empty($errors)) {
            throw new DomainException(reset($errors), '', '', '', $errors);
        }

        auth('front')->login($result['user'], $remember);

        $userId = (int) $result['user']['id'];

        $snsToken = $request->digits('sns_token');
        $snsSessionMap = Session::arr('sns');
        if ($snsToken !== '' && isset($snsSessionMap[$snsToken]) && is_array($snsSessionMap[$snsToken])) {
            $sns = $snsSessionMap[$snsToken];
            $this->registrationService->bindSns($userId, $sns, date('Y-m-d H:i:s'));
        }

        Session::del('promotion_user_sn');

        $returnUrl = $this->safeReturnUrl((string) $request->post('return_url', ''), HOME_URL);
        $redirectUrl = $returnUrl;
        if (Config::get('features.work', false)
            && DB::table('work')->where('user_id', $userId)->where('status', 1)->value('user_id')) {
            $redirectUrl = route('book.work');
        }
        return $this->respond($request, $redirectUrl);
    }

    /**
     * 手机验证码登录表单（route=user/login_phone）
     *
     * @param Request $request
     * @return Response
     */
    public function loginPhone(Request $request)
    {
        $redirect = $this->redirectIfLoggedIn($request);
        if ($redirect) {
            return $redirect;
        }

        // 推广分销：手机号登录页若新建账号，需保留 URL 上的 user_sn 至 Session，
        // 等到 validatePhoneLogin 自动建号时再写入 direct_user_id。
        $userSn = $request->integer('user_sn', 0);
        if ($userSn > 0) {
            Session::set('promotion_user_sn', $userSn);
        }

        $returnUrl = $request->input('return_url') ? $request->input('return_url') : (isset($_SERVER['HTTP_REFERER']) ? urlencode($_SERVER['HTTP_REFERER']) : HOME_URL);
        $returnUrl = $this->safeReturnUrl($returnUrl, HOME_URL);

        $urHere = $this->breadcrumb->build('user', 'user_login_phone');

        return $this->view('user_passport.dwt', [
            // 页面头信息
            'page_title' => $this->seo->pageTitle('user', 'user_login_phone'),

            // 页面骨架
            'rec' => 'login_phone',
            'code_head' => Config::get('site.code_head', ''),
            'ur_here' => $urHere,
            'breadcrumb' => $this->breadcrumb->schema($urHere),

            // 数据
            'token' => csrf()->generate('user_login_phone'),
            'captcha_token' => $this->captcha->tokenSet('login'),
            'head' => lang('user_login_phone'),
            'return_url' => $returnUrl,
        ]);
    }

    /**
     * 手机验证码登录提交（route=user/login_phone_post）
     *
     * @param LoginPhoneFormRequest $formRequest
     * @param Request $request
     * @return Response
     */
    public function loginPhonePost(LoginPhoneFormRequest $formRequest, Request $request)
    {
        $redirect = $this->redirectIfLoggedIn($request);
        if ($redirect) {
            return $redirect;
        }

        $formRequest->validated();

        $mobile = (string) $request->post('mobile', '');
        $error = $this->captcha->consumeCode('login', 'sms', $mobile, (string) $request->post('verification', ''));
        if ($error !== '') {
            $message = lang($error);
            throw new DomainException($message, '', '', '', array('verification' => $message));
        }

        $result = $this->loginService->validatePhoneLogin($mobile, Session::get('promotion_user_sn'), (string) $request->ip());
        if (!empty($result['errors'])) {
            throw new DomainException(reset($result['errors']), '', '', '', $result['errors']);
        }

        Session::del('promotion_user_sn');
        auth('front')->login($result['user'], (bool) $request->post('remember'));

        $userId = (int) $result['user']['id'];

        $redirectUrl = route('user');
        if (Config::get('features.work', false)
            && DB::table('work')->where('user_id', $userId)->value('user_id')) {
            $redirectUrl = route('work');
        }
        return $this->respond($request, $this->safeReturnUrl((string) $request->post('return_url', ''), $redirectUrl));
    }

    /**
     * 忘记密码流程（route=user/password_reset，act=default|password）
     *
     * @param Request $request
     * @return Response
     */
    public function passwordReset(Request $request)
    {
        $redirect = $this->redirectIfLoggedIn($request);
        if ($redirect) {
            return $redirect;
        }

        $act = $request->rec('act', 'default');

        if ($act === 'password') {
            $uid = $request->integer('uid', 0);
            $code = (string) $request->query('code', '');
            if ($uid > 0 || $code !== '') {
                $reset = $uid > 0 && $code !== '' ? (new PasswordResetService())->authorizeMail($uid, $code) : null;
                if ($reset === null) {
                    throw new DomainException(lang('verification_wrong'), route('user.password_reset'));
                }
                Session::set('password_reset_verified', $reset);
                return redirect(route('user.password_reset', array(), array('query' => array('act' => 'password'))));
            }
            $reset = $this->passwordResetGrant();
            if ($reset === null) {
                throw new DomainException(lang('verification_wrong'), route('user.password_reset'));
            }
        }
        $token = csrf()->generate('user_password_reset');

        $urHere = $this->breadcrumb->build('user', 'user_password_reset');
        $viewData = array(
            // 页面头信息
            'page_title' => $this->seo->pageTitle('user', 'user_password_reset'),

            // 页面骨架
            'rec' => 'password_reset',
            'code_head' => Config::get('site.code_head', ''),
            'ur_here' => $urHere,
            'breadcrumb' => $this->breadcrumb->schema($urHere),

            // 数据
            'act' => $act,
            'token' => $token,
        );
        return $this->view('user_passport.dwt', $viewData);
    }

    /**
     * 忘记密码流程提交（route=user/password_reset_post，act=default|password）
     *
     * @param PasswordResetPostFormRequest $formRequest
     * @param Request $request
     * @return Response
     */
    public function passwordResetPost(PasswordResetPostFormRequest $formRequest, Request $request)
    {
        $redirect = $this->redirectIfLoggedIn($request);
        if ($redirect) {
            return $redirect;
        }

        $formRequest->validated();

        $act = $request->post('act', 'default');

        if ($act !== 'password') {
            if (Honeypot::isFilled($request->post(Honeypot::FIELD_NAME, ''))
                || Honeypot::failsTiming($request->post(Honeypot::TIMESTAMP_FIELD, ''), time(), Honeypot::MIN_SECONDS, Honeypot::MAX_SECONDS)
            ) {
                throw new DomainException(lang('illegal'), route('user.password_reset'));
            }

            $username = trim((string) $request->post('username', ''));
            if (!Check::email($username) && !Check::mobile($username)) {
                throw new DomainException(lang('user_username_cue'), route('user.password_reset'));
            }

            $captchaVal = $request->captcha('captcha');
            if (Config::get('site.captcha', false) && !$this->captcha->verify($captchaVal)) {
                throw new DomainException(lang('captcha_wrong'), route('user.password_reset'));
            }

            Session::del('password_reset_verified');
            Session::del('password_reset_version');
            Session::set('verification_purpose', 'password_reset');
            Session::set('action_account', $username);
            Session::set('verification_next_url', route('user.password_reset', [], ['query' => ['act' => 'password']]));
            return redirect(route('user.verify.verification'));
        }

        $reset = $this->passwordResetGrant();
        if ($reset === null) {
            throw new DomainException(lang('verification_wrong'), route('user.password_reset'));
        }

        $user = (new UserPasswordService())->writePassword((int) $reset['user_id'], (string) $request->post('password', ''), '', $reset);
        if (!$user) {
            Session::del('password_reset_verified');
            throw new DomainException(lang('verification_wrong'), route('user.password_reset'));
        }

        (new UserAuthService())->deleteCookie(DOU_TOKEN);
        Session::del('password_reset_verified');
        Session::del('password_reset_version');
        Session::del('action_account');
        Session::del('verification_purpose');
        Session::del('verification_next_url');

        return message()->respond(lang('user_password_reset_success'), route('user.login'), 15);
    }

    /**
     * 读取当前浏览器获得的重置授权。
     *
     * @return array|null 未过期的授权
     */
    private function passwordResetGrant()
    {
        $grant = Session::arr('password_reset_verified');
        return !empty($grant['expires_at']) && $grant['expires_at'] > time() ? $grant : null;
    }

    /**
     * 退出登录（route=user/logout）
     *
     * @return Response
     */
    public function logout()
    {
        auth('front')->logout();
        return redirect(HOME_URL);
    }

    /**
     * 校验登录后的 return_url：只允许站内单斜杠相对路径或同 host 的 http(s) URL。
     *
     * @param mixed $url
     * @param string $default
     * @return string
     */
    private function safeReturnUrl($url, $default)
    {
        $url = trim((string) $url);
        if ($url === '') {
            return $default;
        }

        $decoded = urldecode($url);
        if (preg_match('/[\x00-\x1F\x7F]/', $decoded)) {
            return $default;
        }

        $parts = parse_url($decoded);
        if (is_array($parts) && isset($parts['host'])) {
            $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
            $homeHost = parse_url($default, PHP_URL_HOST);
            if (($scheme === 'http' || $scheme === 'https') && $homeHost && strcasecmp((string) $parts['host'], (string) $homeHost) === 0) {
                return $decoded;
            }
            return $default;
        }

        if (isset($decoded[0]) && $decoded[0] === '/'
            && (!isset($decoded[1]) || ($decoded[1] !== '/' && $decoded[1] !== '\\'))
        ) {
            return $decoded;
        }

        return $default;
    }

    /**
     * 若当前请求来自已登录会员则重定向至会员中心
     *
     * @param Request $request
     * @return Response|null
     */
    private function redirectIfLoggedIn(Request $request)
    {
        if (auth('front') && auth('front')->check()) {
            $url = route('user');
            if ($request->wantsJson()) {
                return $this->respond($request, $url);
            }
            return redirect($url);
        }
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
