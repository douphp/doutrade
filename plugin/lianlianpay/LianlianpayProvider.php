<?php

namespace Dou\Plugin\Lianlianpay;

use Dou\Core\Infra\Plugin\Contract\PaymentPluginProviderInterface;
use Dou\Core\Infra\Plugin\Dto\PaymentCallbackPayload;
use Dou\Core\Infra\Plugin\Dto\PaymentRequest;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 连连支付 Provider。
 */
class LianlianpayProvider implements PaymentPluginProviderInterface
{
    /** @var LianlianpayService */
    private $service;

    /**
     * @param LianlianpayService $service
     */
    public function __construct(LianlianpayService $service)
    {
        $this->service = $service;
    }

    /**
     * @return string
     */
    public function pluginId()
    {
        return 'lianlianpay';
    }

    /**
     * @return array
     */
    public function meta()
    {
        return array(
            'name' => 'lianlianpay',
            'description' => '连连支付。',
            'ver' => '1.0',
            'plugin_group' => 'payment',
            'allow_client' => 'ALL',
            'config' => array(
                array(
                    'field' => 'oid_partner',
                    'name' => '商户编号',
                    'desc' => '连连支付商户后台「商户信息」中的 18 位商户编号。',
                    'value' => '',
                ),
                array(
                    'field' => 'rsa_private_key',
                    'name' => '商户私钥',
                    'type' => 'textarea',
                    'desc' => '连连支付商户后台「密钥管理」下载的商户私钥文件内容，需完整保留首尾标记与换行。',
                    'value' => '',
                ),
                array(
                    'field' => 'key',
                    'name' => '安全检验码',
                    'desc' => '连连支付商户后台设置的安全校验码（MD5 密钥），与商户编号配对；回调地址由插件随下单请求自动提交，商户后台无需填写。',
                    'value' => '',
                ),
            ),
        );
    }

    /**
     * @param PaymentRequest $request
     * @return string
     */
    public function start(PaymentRequest $request)
    {
        return $this->service->start($request);
    }

    /**
     * @param PaymentCallbackPayload $payload
     * @return string
     */
    public function notify(PaymentCallbackPayload $payload)
    {
        return $this->service->notify($payload);
    }

    /**
     * @param PaymentCallbackPayload $payload
     * @return string
     */
    public function finish(PaymentCallbackPayload $payload)
    {
        return $this->service->finish($payload);
    }
}
