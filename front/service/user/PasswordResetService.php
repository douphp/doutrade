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

namespace Dou\Front\Service\User;

use Dou\Core\Domain\User\UserStatus;
use Dou\Core\Facade\DB;
use Dou\Core\Foundation\Configuration\Config;
use Dou\Core\Infra\Log\Log;
use Dou\Core\Infra\Security\Captcha;
use Dou\Core\Service\BaseService;
use Dou\Core\Service\User\UserPasswordService;
use Dou\Core\Support\Check;
use Dou\Front\Service\Mail\SiteMail;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 会员密码找回的验证码和邮件凭据。
 */
class PasswordResetService extends BaseService
{
    const MAIL_TTL = 3600;
    const GRANT_TTL = 600;

    /**
     * 下发找回验证码，并绑定请求时的账号版本。
     *
     * @param string $account 用户填写的手机号或邮箱
     * @return array 受理结果
     */
    public function sendResetCode($account)
    {
        $account = trim($account);
        $field = Check::email($account) ? 'email' : 'mobile';
        $user = DB::table('user')->where($field, $account)->find();
        $deliver = $this->canRecover($user);
        $result = (new Captcha())->sendCode($field === 'email' ? 'email' : 'sms', $account, false, $deliver);
        if (!empty($result['retry_after']) && empty($result['provider_limited'])) {
            return $result;
        }

        return array(
            'code' => 'success',
            'msg' => lang('user_password_reset_received'),
            'verification' => $deliver && isset($result['verification']) ? $result['verification'] : array(),
            'version' => $deliver ? UserPasswordService::credentialVersion($user, $field) : '',
        );
    }

    /**
     * 申请发送邮件链接，投递失败时保留之前的链接。
     *
     * @param string $email 收件邮箱
     * @return array|null 限流或不可用结果
     */
    public function sendResetMail($email)
    {
        $baseUrl = trim((string) Config::get('site.domain', ''));
        if (!Check::siteUrl($baseUrl)) {
            return array('unavailable' => true);
        }

        $limit = (new Captcha())->claimSend('email', $email);
        if ($limit) {
            return $limit;
        }

        try {
            DB::transaction(function () use ($email, $baseUrl) {
                $user = DB::table('user')->where('email', $email)->lock()->find();
                if (!$this->canRecover($user)) {
                    return;
                }

                $token = bin2hex(Captcha::verificationRandomBytes(32));
                $updated = DB::table('user')->where('id', $user['id'])->data(array(
                    'reset_token' => hash('sha256', $token),
                    'reset_token_expires_at' => date('Y-m-d H:i:s', time() + self::MAIL_TTL),
                ))->update();
                if (!$updated) {
                    throw new \RuntimeException('reset_token_write_failed');
                }

                $url = rtrim($baseUrl, '/') . '/index.php?route=user/password_reset&act=password'
                    . '&uid=' . (int) $user['id'] . '&code=' . urlencode($token);
                if (!SiteMail::sendUserPasswordResetMail($email, lang_all(), $user, $url)) {
                    throw new \RuntimeException('reset_mail_failed');
                }
            });
        } catch (\Exception $e) {
            Log::error('Password recovery mail request failed', array(
                'channel' => 'mail',
                'category' => in_array($e->getMessage(), array('reset_token_write_failed', 'reset_mail_failed'), true)
                    ? $e->getMessage() : 'unexpected_failure',
                'request_id' => \Dou\Core\Web\Http\ApiResponse::requestId(),
            ));
        }

        return null;
    }

    /**
     * 从邮件中的链接创建网页重置授权。
     *
     * @param int $userId 会员 ID
     * @param string $code 邮件凭据
     * @return array|null 重置授权
     */
    public function authorizeMail($userId, $code)
    {
        if (!Check::siteUrl(trim((string) Config::get('site.domain', '')))) {
            return null;
        }

        $user = DB::table('user')->where('id', $userId)->find();
        $hash = hash('sha256', $code);
        if (!$this->canRecover($user) || empty($user['email']) || empty($user['reset_token'])
            || !hash_equals((string) $user['reset_token'], $hash)) {
            return null;
        }
        $expires = strtotime((string) $user['reset_token_expires_at']);
        if (!$expires || $expires <= time()) {
            return null;
        }

        return array(
            'user_id' => (int) $user['id'],
            'account' => (string) $user['email'],
            'field' => 'email',
            'version' => UserPasswordService::credentialVersion($user, 'email'),
            'token_hash' => $hash,
            'expires_at' => min($expires, time() + self::GRANT_TTL),
        );
    }

    /**
     * 从已验证的验证码创建重置授权。
     *
     * @param string $account 已验证的联系方式
     * @param string $version 发送验证码时绑定的账号版本
     * @return array|null 重置授权
     */
    public function authorizeCode($account, $version)
    {
        $field = Check::email($account) ? 'email' : 'mobile';
        $user = DB::table('user')->where($field, $account)->find();
        if (!$this->canRecover($user) || $version === '' || !hash_equals(UserPasswordService::credentialVersion($user, $field), $version)) {
            return null;
        }

        return array(
            'user_id' => (int) $user['id'],
            'account' => (string) $user[$field],
            'field' => $field,
            'version' => $version,
            'expires_at' => time() + self::GRANT_TTL,
        );
    }

    /**
     * 检查会员是否可找回密码。
     *
     * @param array|null $user 会员数据
     * @return bool 是否可找回
     */
    private function canRecover($user)
    {
        return is_array($user) && UserStatus::normalize($user['status']) === UserStatus::ACTIVE;
    }
}
