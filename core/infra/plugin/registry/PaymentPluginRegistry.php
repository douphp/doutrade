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

namespace Dou\Core\Infra\Plugin\Registry;

use Dou\Core\Foundation\Container\Container;
use Dou\Core\Infra\Log\Log;
use Dou\Core\Infra\Plugin\Contract\MiniProgramPaymentProviderInterface;
use Dou\Core\Infra\Plugin\Contract\PaymentPluginProviderInterface;
use Dou\Core\Infra\Plugin\ManifestValidator;
use Dou\Core\Infra\Plugin\PluginDiscovery;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 支付插件注册中心（自动发现 manifest + provider）。
 */
class PaymentPluginRegistry
{
    /** @var Container */
    private $container;

    /** @var array<string,string> pluginId => providerClass */
    private $providerClassMap = array();

    /** @var array<string,PaymentPluginProviderInterface> */
    private $providerInstances = array();

    /**
     * @return void
     */
    public function __construct()
    {
        $this->container = Container::getInstance();
        $this->discover();
    }

    /**
     * 返回已发现的支付插件元信息。
     *
     * @return array
     */
    public function allMeta()
    {
        $list = array();
        foreach ($this->providerClassMap as $pluginId => $className) {
            unset($className);
            $provider = $this->provider($pluginId);
            if ($provider === null) {
                continue;
            }
            $meta = $provider->meta();
            if (!is_array($meta)) {
                continue;
            }
            $meta['slug'] = $pluginId;
            if (!isset($meta['plugin_group'])) {
                $meta['plugin_group'] = 'payment';
            }
            if (!isset($meta['allow_client'])) {
                $meta['allow_client'] = 'ALL';
            }
            if (!isset($meta['config']) || !is_array($meta['config'])) {
                $meta['config'] = array();
            }
            $list[] = $meta;
        }

        return $list;
    }

    /**
     * 按插件 ID 获取 provider。
     *
     * @param string $pluginId
     * @return PaymentPluginProviderInterface|null
     */
    public function provider($pluginId)
    {
        $pluginId = strtolower(trim((string) $pluginId));
        if ($pluginId === '' || !isset($this->providerClassMap[$pluginId])) {
            return null;
        }

        if (isset($this->providerInstances[$pluginId])) {
            return $this->providerInstances[$pluginId];
        }

        $className = $this->providerClassMap[$pluginId];
        if (!class_exists($className)) {
            return null;
        }

        $instance = $this->container->make($className);
        if (!$instance instanceof PaymentPluginProviderInterface) {
            return null;
        }

        $this->providerInstances[$pluginId] = $instance;
        return $instance;
    }

    /**
     * 是否为受支持的支付插件。
     *
     * @param string $pluginId
     * @return bool
     */
    public function has($pluginId)
    {
        return $this->provider($pluginId) !== null;
    }

    /**
     * 是否具备小程序支付能力。
     *
     * @param string $pluginId
     * @return bool
     */
    public function supportsMiniProgram($pluginId)
    {
        $provider = $this->provider($pluginId);

        return $provider instanceof MiniProgramPaymentProviderInterface;
    }

    /**
     * 扫描插件目录下的 manifest.php 自动发现支付 Provider。
     *
     * @return void
     */
    private function discover()
    {
        foreach (PluginDiscovery::manifests() as $dirName => $manifest) {
            unset($dirName);

            // 校验 manifest 结构（白名单键 + provider FQCN 命名空间约束），通过才取 provider 类名
            $providerClass = ManifestValidator::extractProvider($manifest, 'payment');
            if ($providerClass === null) {
                continue;
            }
            if (!class_exists($providerClass)) {
                continue;
            }
            // 构造 Provider 可能因其依赖的可选模块未安装而失败：支付插件的 Service
            // 硬注入了 order 模块下发的 {@see \Dou\Core\Service\Payment\PaymentService}，
            // 未装 order 模块时该类不在磁盘，容器解析构造参数会抛 RuntimeException。
            // 按发现阶段既有的「静默跳过」约定处理：单个插件依赖缺失不应拖垮整个注册中心，
            // 否则后台 route=plugin 页在构造 PluginService 时即崩溃。跳过项记 debug 便于排查。
            try {
                $provider = $this->container->make($providerClass);
            } catch (\Exception $e) {
                $this->logSkipped($providerClass, $e);
                continue;
            } catch (\Throwable $e) {
                $this->logSkipped($providerClass, $e);
                continue;
            }
            if (!$provider instanceof PaymentPluginProviderInterface) {
                continue;
            }

            $pluginId = strtolower(trim((string) $provider->pluginId()));
            if ($pluginId === '') {
                continue;
            }
            $this->providerInstances[$pluginId] = $provider;
            $this->providerClassMap[$pluginId] = $providerClass;
        }
    }

    /**
     * 记录被跳过的 Provider。
     *
     * @param string $providerClass
     * @param \Exception|\Throwable $e
     * @return void
     */
    private function logSkipped($providerClass, $e)
    {
        Log::debug('payment plugin provider skipped: dependency unavailable', array(
            'channel' => 'plugin',
            'group' => 'payment',
            'provider' => $providerClass,
            'reason' => $e->getMessage(),
        ));
    }
}
