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

namespace Dou\Core\Infra\Plugin;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 插件目录发现（单请求缓存）。
 *
 * 三个 Registry 过去各自 scandir + include manifest，同一请求最多扫描三遍；
 * 这里统一扫描一次，按目录名返回 manifest，由各 Registry 再按分组过滤。
 */
class PluginDiscovery
{
    /** @var array|null 目录名 => manifest 数组 */
    private static $manifests = null;

    /**
     * @return array
     */
    public static function manifests()
    {
        if (self::$manifests !== null) {
            return self::$manifests;
        }

        $root = defined('PLUGIN_PATH') ? PLUGIN_PATH : '';
        if ($root === '' || !is_dir($root)) {
            return self::$manifests = array();
        }

        $dirs = scandir($root);
        if (!is_array($dirs)) {
            return self::$manifests = array();
        }

        $manifests = array();
        foreach ($dirs as $dirName) {
            if ($dirName === '.' || $dirName === '..') {
                continue;
            }
            $manifestPath = $root . $dirName . '/manifest.php';
            if (!is_file($manifestPath)) {
                continue;
            }
            $manifests[$dirName] = include $manifestPath;
        }

        return self::$manifests = $manifests;
    }

    /**
     * 清空缓存（测试/热重载场景）。
     *
     * @return void
     */
    public static function reset()
    {
        self::$manifests = null;
    }
}
