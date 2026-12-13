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

namespace Dou\Front\Middleware;

use Dou\Core\Domain\User\UserStatus;
use Dou\Core\Facade\DB;
use Dou\Core\Facade\Session;
use Dou\Front\Controller\Geo\GeoController;

use Dou\Core\Foundation\Api\ApiCodes;
use Dou\Core\Foundation\Middleware\AbstractUserAuthMiddleware;
use Dou\Core\Web\Http\ApiResponse;
use Dou\Core\Web\Http\HttpResponseException;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 前台会员认证中间件
 *
 * 共有鉴权骨架（路由段 → UserAuthPolicy 决策 → 三态分支 + work 子策略）由
 * {@see AbstractUserAuthMiddleware} 承载；本类只负责前台特有的：
 * - 走 `auth('front')` guard 解析登录态、注入身份缓存
 * - 拒绝时跳登录页（XHR `from=js` 改返 JSON 401 + jump_url）
 */
class UserAuthMiddleware extends AbstractUserAuthMiddleware
{
    /**
     * @return string
     */
    protected function configFile()
    {
        return FRONT_PATH . 'init/middleware.php';
    }

    /**
     * @return array
     */
    protected function resolveContext()
    {
        $auth = auth('front');
        if (!$auth || !method_exists($auth, 'resolveUserContext')) {
            return array('ok' => false);
        }

        $request = request();
        if ($request->routeModule() === 'geo' && ($delegation = Session::arr(GeoController::DELEGATION))) {
            $sub = $request->routeSub();
            $action = $request->routeAction();
            $workbench = array('user', 'profile', 'keyword', 'knowledge', 'image', 'template',
                'article', 'check', 'site', 'report', 'analysis', 'fact', 'package');
            if ((in_array($sub, $workbench, true) && !($sub === 'package' && $action === 'subscribe'))
                || ($sub === '' && in_array($action, array('exit_enter', 'exitenter'), true))) {
                return $this->resolveDelegation($delegation);
            }
        }

        return $auth->requestContext();
    }

    /**
     * 仅为本次 GEO 工作台请求装配委托会员身份。
     *
     * @param array $delegation 委托会话
     * @return array 请求身份上下文
     */
    private function resolveDelegation(array $delegation)
    {
        if ((int) $delegation['expires'] <= time()) {
            Session::del(GeoController::DELEGATION);
            return array('ok' => false);
        }

        $row = DB::table('user')->where('id', (int) $delegation['user_id'])->find();
        if (!$row || UserStatus::normalize($row['status']) !== UserStatus::ACTIVE) {
            Session::del(GeoController::DELEGATION);
            return array('ok' => false);
        }

        $field = !empty($row['email']) ? 'email' : 'mobile';

        return array(
            'ok' => true,
            'row' => $row,
            'field' => $field,
            'userProfile' => user()->buildUserProfile($row, $field),
            'userId' => (int) $row['id'],
            'work' => array(),
            'workId' => 0,
        );
    }

    /**
     * @param array $context
     * @return void
     */
    protected function inject(array $context)
    {
        auth('front')->hydrate($context);
    }

    /**
     * @return bool
     */
    protected function hasWorkIdentity()
    {
        return (int) auth('front')->workId() > 0;
    }

    /**
     * @return void
     */
    protected function rejectUnauthenticated()
    {
        $message = lang_has('login_timeout') ? (string) lang('login_timeout') : 'Unauthorized';
        $request = request();
        $returnUrl = in_array($request->method(), array('GET', 'HEAD'), true)
            ? $request->server('REQUEST_URI', '') : $request->header('Referer', '');
        if (!$returnUrl) {
            $returnUrl = route('user');
        }
        $loginUrl = route('user.login', array(), array('query' => array('return_url' => $returnUrl)));
        if ($request->wantsJson() || $request->input('from') === 'js') {
            ApiResponse::throwError(ApiCodes::UNAUTHORIZED, $message, array(), 401, array('jump_url' => $loginUrl));
        }

        throw new HttpResponseException(redirect($loginUrl));
    }

    /**
     * @return void
     */
    protected function rejectForbidden()
    {
        throw new HttpResponseException(redirect(route('user')));
    }
}
