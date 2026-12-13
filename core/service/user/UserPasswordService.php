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

namespace Dou\Core\Service\User;

use Dou\Core\Domain\User\UserStatus;
use Dou\Core\Facade\DB;
use Dou\Core\Service\BaseService;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 会员修改和重置密码服务。
 *
 * 用户中心继续兼容旧 MD5 密码，新密码统一写入 bcrypt。
 */
class UserPasswordService extends BaseService
{
    /** 自动建号只写入不可猜测的随机密码；随机源不可用时拒绝建号。 */
    public static function createGeneratedPassword()
    {
        if (function_exists('random_bytes')) {
            $bytes = random_bytes(32);
        } else {
            $strong = false;
            $bytes = function_exists('openssl_random_pseudo_bytes') ? openssl_random_pseudo_bytes(32, $strong) : false;
            if (!$strong || !is_string($bytes) || strlen($bytes) !== 32) {
                throw new \RuntimeException('Secure password generation failed');
            }
        }
        return password_hash(bin2hex($bytes), PASSWORD_BCRYPT);
    }

    /** 历史自动建号密码与创建时间同源，禁止继续作为密码凭据使用。 */
    public static function isLegacyGeneratedPassword(array $user, $input)
    {
        if (!preg_match('/^rand([0-9]{10,11})$/', (string) $input, $match)) {
            return false;
        }
        $created = !empty($user['created_at']) ? strtotime((string) $user['created_at']) : false;
        return $created !== false && abs((int) $match[1] - $created) <= 3;
    }

    /**
     * 验证原密码并修改为新密码。
     *
     * @param int $userId
     * @param string $oldPasswordInput
     * @param string $newPassword
     * @return array{ok:bool,user:?array,errors:array}
     */
    public function verifyAndChangePassword($userId, $oldPasswordInput, $newPassword)
    {
        $user = DB::table('user')->where('id', $userId)->find();
        $oldStored = is_array($user) ? (string) $user['password'] : '';
        $errors = array();

        if (!$user || self::isLegacyGeneratedPassword($user, $oldPasswordInput)) {
            return array('ok' => false, 'user' => null, 'errors' => array('old_password' => lang('user_old_password_cue')));
        }

        if (strlen($oldStored) == 32 && ctype_xdigit($oldStored)) {
            if (md5($oldPasswordInput) !== $oldStored) {
                $errors['old_password'] = lang('user_old_password_cue');
            }
        } else {
            if (!password_verify($oldPasswordInput, $oldStored)) {
                $errors['old_password'] = lang('user_old_password_cue');
            }
        }

        if ($errors) {
            return array('ok' => false, 'user' => null, 'errors' => $errors);
        }

        $user = $this->writePassword($userId, $newPassword, $oldStored);
        if (!$user) {
            return array('ok' => false, 'user' => null, 'errors' => array('old_password' => lang('user_old_password_cue')));
        }

        return array('ok' => true, 'user' => $user, 'errors' => array());
    }


    /**
     * 生成与密码和当前联系方式绑定的授权版本。
     *
     * @param array $user 会员数据
     * @param string $field 联系方式字段
     * @return string 授权版本
     */
    public static function credentialVersion(array $user, $field)
    {
        return hash_hmac('sha256', $user['id'] . '|' . $user['password'] . '|' . $field . '|' . $user[$field], DOU_SHELL);
    }

    /**
     * 在事务内验证原密码或重置授权，并更新密码与会话凭据。
     *
     * @param int $userId 会员 ID
     * @param string $password 新密码
     * @param string $oldHash 已核验的原密码哈希
     * @param array $grant 重置授权
     * @return array|null 更新后的会员数据
     */
    public function writePassword($userId, $password, $oldHash, array $grant = array())
    {
        $hash = password_hash($password, PASSWORD_BCRYPT);
        if (!is_string($hash) || $hash === '') {
            throw new \RuntimeException('Password hashing failed');
        }

        $user = DB::transaction(function () use ($userId, $hash, $oldHash, $grant) {
            $user = DB::table('user')->where('id', $userId)->lock()->find();
            if (!is_array($user)) {
                return null;
            }
            if ($grant) {
                $field = $grant['field'];
                if (UserStatus::normalize($user['status']) !== UserStatus::ACTIVE
                    || $grant['expires_at'] <= time() || (string) $user[$field] !== $grant['account']
                    || !hash_equals(self::credentialVersion($user, $field), $grant['version'])) {
                    return null;
                }
                if (isset($grant['token_hash']) && (!hash_equals((string) $user['reset_token'], $grant['token_hash'])
                    || strtotime((string) $user['reset_token_expires_at']) <= time())) {
                    return null;
                }
            } elseif (!hash_equals((string) $user['password'], $oldHash)) {
                return null;
            }

            $data = array(
                'password' => $hash,
                'reset_token' => '',
                'reset_token_expires_at' => null,
                'token' => '',
                'token_expires_at' => null,
                'login_fail_count' => 0,
                'login_locked_at' => null,
            );
            if (!DB::table('user')->where('id', $userId)->data($data)->update()
                || (new ApiTokenService())->revokeAllForUser($userId) === false) {
                throw new \RuntimeException('Password persistence failed');
            }

            return array_replace($user, $data);
        });

        if ($user) {
            audit()->writeUserLog($userId, UserLogAction::PASSWORD_CHANGE, 1);
        }

        return $user;
    }
}
