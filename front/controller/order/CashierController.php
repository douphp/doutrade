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

namespace Dou\Front\Controller\Order;

use Dou\Core\Facade\DB;
use Dou\Core\Facade\Session;
use Dou\Core\Foundation\Api\ApiCodes;
use Dou\Core\Foundation\Configuration\Config;
use Dou\Core\Foundation\Exception\DomainException;
use Dou\Core\Foundation\Extension\Module;
use Dou\Core\Infra\Log\Log;
use Dou\Core\Infra\Plugin\Dto\PaymentRequest;
use Dou\Core\Infra\Plugin\PluginClient;
use Dou\Core\Service\Attachment\AttachmentUploadOptions;
use Dou\Core\Service\Order\OrderService as OrderCore;
use Dou\Core\Service\Payment\PaymentCurrencyPolicy;
use Dou\Core\Service\Payment\PaymentService;
use Dou\Core\Support\Util;
use Dou\Core\Web\Http\ApiResponse;
use Dou\Core\Web\Http\Request;
use Dou\Core\Web\Http\Response;
use Dou\Core\Web\Http\UploadedFile;
use Dou\Front\Controller\BaseController;
use Dou\Front\Request\Order\ChargeFormRequest;
use Dou\Front\Service\Nav\NavigationBuilder;
use Dou\Front\Service\Order\CashierService;
use Dou\Front\Service\Seo\SeoResolver;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 收银台控制器（route=order/cashier[/...]）
 */
class CashierController extends BaseController
{
    /** @var CashierService */
    private $cashierService;

    /** @var OrderCore */
    private $order;

    /** @var PaymentService */
    private $paymentService;

    /** @var NavigationBuilder */
    private $nav;

    /** @var SeoResolver */
    private $seo;

    /**
     * @param CashierService $cashierService 收银台业务
     * @param OrderCore $orderCore
     * @param PaymentService $paymentService
     * @param NavigationBuilder $nav
     * @param SeoResolver $seo
     */
    public function __construct(
        CashierService $cashierService,
        OrderCore $orderCore,
        PaymentService $paymentService,
        NavigationBuilder $nav,
        SeoResolver $seo
    ) {
        $this->cashierService = $cashierService;
        $this->order = $orderCore;
        $this->paymentService = $paymentService;
        $this->nav = $nav;
        $this->seo = $seo;
    }

    /**
     * 收银台（route=order/cashier）
     *
     * @param Request $request
     * @return Response
     */
    public function index(Request $request)
    {
        $resp = $this->assertLogin($request);
        if ($resp) {
            return $resp;
        }

        $orderSn = $request->digits('order_sn');
        $order = $this->cashierService->getCashierOrder(auth('front')->id(), $orderSn);
        if (!$order) {
            return redirect(route('user'));
        }

        $order['charge_url'] = route('order.cashier.charge');
        $order['cashier_token'] = csrf()->token('static_user');
        $order['order_link'] = route('order.user.show', ['order_sn' => $order['order_sn']]);
        if (\Dou\Core\Service\Vip\VipService::fulfillment($order) === 'reorder') {
            return redirect($order['order_link']);
        }

        $remaining = $this->cashierService->remainingAmount($order);
        $order['gateway_remain_format'] = Util::formatCurrency($remaining, currency()->contextForOrder($order));

        return $this->view('order.dwt', [
            // 页面头信息
            'page_title' => $this->seo->pageTitle('order_cashier'),

            // 页面骨架
            'rec' => 'cashier',

            // 数据
            'head' => lang('order_cashier'),
            'order' => $order,
            'payment_list' => $this->order->getPaymentList((string) $order['currency_code'], $order['module']),
        ]);
    }

    /**
     * 发起支付（route=order/cashier/charge，POST）。
     *
     * cashier 选定支付方式后 form POST 到这里；本方法负责：
     * 1. token 校验、订单归属校验
     * 2. 写订单 pay_id（保留兼容字段）
     * 3. 通过 PaymentService 创建 dou_order_payment 行（status=pending）
     * 4. 调起对应支付插件 provider，把第三方 HTML 直接返回给浏览器
     *
     * 离线付款 / 货到付款仍走各自独立入口（order/cashier/pay_evidence、order/cashier/cod），
     * 不经过本方法。
     *
     * @param ChargeFormRequest $formRequest
     * @param Request $request
     * @return Response
     */
    public function charge(ChargeFormRequest $formRequest, Request $request)
    {
        $resp = $this->assertLogin($request);
        if ($resp) {
            return $resp;
        }

        $data = $formRequest->validated();
        $orderSn = isset($data['order_sn']) ? (string) $data['order_sn'] : '';
        $payId = strtolower(trim(isset($data['pay_id']) ? (string) $data['pay_id'] : ''));
        if ($payId === 'wallet' || (string) $request->input('use_wallet', '') === '1') {
            return message()->respond(lang('order_payment_invalid', lang('illegal')), route('order.user'));
        }
        if ($payId !== '' && !preg_match('/^[a-z0-9_-]+$/', $payId)) {
            return message()->respond(lang('illegal'), route('order.cashier', [], ['query' => ['order_sn' => $orderSn]]));
        }
        if ($payId === '') {
            return message()->respond(lang('illegal'), route('order.cashier', [], ['query' => ['order_sn' => $orderSn]]));
        }
        if (PluginClient::isDeprecated($payId)) {
            return message()->respond(lang('order_payment_invalid', lang('illegal')), route('order.cashier', [], ['query' => ['order_sn' => $orderSn]]));
        }

        $userId = (int) auth('front')->id();
        $order = $this->cashierService->getPayOrder($userId, $orderSn);
        if (!$order) {
            return redirect(route('user'));
        }

        $cashierUrl = route('order.cashier', [], ['query' => ['order_sn' => $order['order_sn']]]);
        $methods = $this->order->getPaymentList((string) $order['currency_code'], $order['module'], PluginClient::WEB);
        if (!in_array($payId, array_column($methods, 'id'), true)) {
            return message()->respond(lang('order_payment_invalid', lang('illegal')), $cashierUrl);
        }
        $this->paymentService->closePendingWalletIntents($orderSn, 'wallet payment disabled');

        // 先校验网关，避免用户选错支付方式时已经发生余额扣款
        $provider = null;
        if ($payId !== '') {
            $payPlugin = plugin()->getWithConfig($payId);
            if (!is_array($payPlugin)
                || !isset($payPlugin['plugin_group'])
                || (string) $payPlugin['plugin_group'] !== 'payment'
                || empty($payPlugin['name'])
            ) {
                return redirect($cashierUrl);
            }

            $pluginRegistry = Module::make('plugin.registry_aggregator');
            if (!is_object($pluginRegistry) || !method_exists($pluginRegistry, 'payment')) {
                return redirect($cashierUrl);
            }

            $paymentGroup = $pluginRegistry->payment();
            if (!is_object($paymentGroup) || !method_exists($paymentGroup, 'provider')) {
                return redirect($cashierUrl);
            }

            $provider = $paymentGroup->provider($payId);
            if ($provider === null) {
                return redirect($cashierUrl);
            }

            // 网关必须支持订单币种，避免把外币金额交给只认一种币的插件
            $orderCtx = currency()->contextForOrder($order);
            $pluginRow = plugin()->getBySlug($payId);
            $rawConfig = isset($pluginRow['config']) ? $pluginRow['config'] : array();
            if (!PaymentCurrencyPolicy::supports($payId, $orderCtx['code'], $rawConfig)) {
                return message()->respond(
                    lang('order_payment_currency_unsupported', lang('order_payment_invalid', lang('illegal'))),
                    $cashierUrl
                );
            }
        }

        try {
            $payment = $this->paymentService->prepareAttempt($userId, $orderSn, $payId, PluginClient::WEB);
        } catch (\Exception $e) {
            Log::orderEvent('payment_start_failed', array('order_sn' => $orderSn, 'gateway' => $payId, 'client' => PluginClient::WEB, 'reason' => 'attempt_write_failed'), 'error');
            return message()->respond(lang('order_payment_start_failed'), $cashierUrl);
        }
        if (!$payment) {
            return message()->respond(lang('order_status_cannot_pay', lang('illegal')), $cashierUrl);
        }
        if ((float) $payment['amount'] <= 0) {
            if ($this->paymentService->tryFinalizeOrder((string) $order['order_sn'])) {
                return redirect(route('order.user.show', ['order_sn' => $order['order_sn']]));
            }
            return message()->respond(lang('order_payment_invalid', lang('illegal')), $cashierUrl);
        }

        $paymentSn = (string) $payment['payment_sn'];
        $logContext = array('order_sn' => $orderSn, 'payment_sn' => $paymentSn, 'gateway' => $payId, 'client' => PluginClient::WEB);
        $saved = $this->paymentService->requestData($payment);
        $html = isset($saved['web_action']) ? (string) $saved['web_action'] : Session::get('payment_start_html', '', $paymentSn);
        if ($payment['reused'] && $html === '' && !in_array($payId, array('offlinepay', 'cod'), true)) {
            return message()->respond(lang('order_pay_confirming', lang('order_status_cannot_pay')), $cashierUrl);
        }
        if ($html === '') {
            try {
                $html = $provider->start(new PaymentRequest(
                    $payId, $paymentSn, $orderSn, (float) $payment['amount'], (string) $payment['currency_code'], strtotime($payment['expired_at'])
                ));
            } catch (\Exception $e) {
                $this->paymentService->markClosed($paymentSn, 'provider start failed');
                Log::orderEvent('payment_start_failed', $logContext + array('reason' => 'gateway_start_failed'), 'error');
                return message()->respond($e instanceof DomainException ? $e->getMessage() : lang('order_payment_start_failed'), $cashierUrl);
            } catch (\Throwable $e) {
                $this->paymentService->markClosed($paymentSn, 'provider start failed');
                Log::orderEvent('payment_start_failed', $logContext + array('reason' => 'gateway_start_failed'), 'error');
                return message()->respond(lang('order_payment_start_failed'), $cashierUrl);
            }
            if (!is_string($html) || $html === '') {
                $this->paymentService->markClosed($paymentSn, 'provider start returned empty');
                Log::orderEvent('payment_start_failed', $logContext + array('reason' => 'gateway_response_empty'), 'error');
                return message()->respond(lang('order_payment_start_failed'), $cashierUrl);
            }
            $wx = $payId === 'wxpay' ? $this->paymentService->findBySn($paymentSn) : null;
            $details = $wx ? $this->paymentService->requestData($wx) : array();
            if (isset($details['wx_mode']) && $details['wx_mode'] === 'jsapi') {
                Session::set('payment_start_html', $html, $paymentSn);
            } elseif (!$this->paymentService->saveRequestData($paymentSn, array('web_action' => $html))) {
                return message()->respond(lang('order_status_cannot_pay', lang('illegal')), $cashierUrl);
            }
        }
        Log::orderEvent('payment_started', $logContext + array('result' => $payment['reused'] ? 'reused' : 'created'));

        $order['cashier_url'] = $cashierUrl;

        return $this->view('order.dwt', [
            // 页面头信息
            'page_title' => $this->seo->pageTitle('order_cashier'),

            // 页面骨架
            'rec' => 'charge',

            // 数据
            'head' => lang('order_cashier'),
            'order' => $order,
            'payment' => (string) $html,
        ]);
    }

    /**
     * 微信公众号 OAuth GET 续接：只恢复会话中已授权的同一次支付。
     *
     * @param Request $request 当前请求
     * @return Response 收银台页面、跳转或错误提示响应
     */
    public function wxpay_oauth(Request $request)
    {
        $resp = $this->assertLogin($request);
        if ($resp) {
            return $resp;
        }
        $state = $request->get('state', '');
        $code = $request->get('code', '');
        if (!is_string($state) || !preg_match('/^[a-f0-9]{64}$/', $state)) {
            return redirect(route('order.user'));
        }
        $context = Session::get('wxpay_oauth', array(), $state);
        if (!is_array($context) || empty($context['state']) || !hash_equals((string) $context['state'], $state)) {
            return redirect(route('order.user'));
        }
        // 验证过的 state 只消费一次，拒绝重放授权 code。
        Session::del('wxpay_oauth', $state);
        if (!is_string($code) || $code === '' || strlen($code) > 512
            || !isset($context['user_id'], $context['expires'], $context['payment_sn'], $context['order_sn'], $context['amount'], $context['currency'], $context['appid'])
            || (int) $context['user_id'] !== (int) auth('front')->id() || (int) $context['expires'] <= time()) {
            return redirect(route('order.user'));
        }
        $payment = $this->paymentService->findBySn($context['payment_sn']);
        $order = $this->cashierService->getPayOrder((int) auth('front')->id(), $context['order_sn']);
        if (!$payment || !$order || (string) $payment['gateway'] !== 'wxpay' || (string) $payment['status'] !== 'pending'
            || (string) $payment['order_sn'] !== (string) $context['order_sn'] || (int) $payment['order_id'] !== (int) $order['order_id']
            || (!empty($payment['expired_at']) && strtotime($payment['expired_at']) <= time())
            || (string) $context['currency'] !== 'CNY' || (string) $payment['currency_code'] !== 'CNY' || (string) $order['currency_code'] !== 'CNY'
            || abs((float) $payment['amount'] - (float) $context['amount']) >= 0.005
            || abs($this->cashierService->remainingAmount($order) - (float) $context['amount']) >= 0.005) {
            return redirect(route('order.user'));
        }
        $cashierUrl = route('order.cashier', array(), array('query' => array('order_sn' => $order['order_sn'])));
        try {
            $provider = Module::make('plugin.registry_aggregator')->payment()->provider('wxpay');
            if (!$provider instanceof \Dou\Plugin\Wxpay\WxpayProvider) {
                throw new DomainException('微信支付当前不可用。', $cashierUrl);
            }
            $html = $provider->resumeJsapi(new PaymentRequest('wxpay', $payment['payment_sn'], $order['order_sn'], $payment['amount'], 'CNY', strtotime($payment['expired_at'])), $code, $context['appid']);
            if (!is_string($html) || $html === '') {
                throw new DomainException('微信支付启动失败，请重试。', $cashierUrl);
            }
            Session::set('payment_start_html', $html, $payment['payment_sn']);
        } catch (\Exception $e) {
            $this->paymentService->markClosed($payment['payment_sn'], 'wxpay oauth resume failed');
            Log::orderEvent('payment_start_failed', array('order_sn' => $order['order_sn'], 'payment_sn' => $payment['payment_sn'], 'gateway' => 'wxpay', 'reason' => 'oauth_resume_failed'), 'error');
            return message()->respond(lang('order_payment_start_failed'), $cashierUrl);
        }
        $order['cashier_url'] = $cashierUrl;
        return $this->view('order.dwt', array(
            'page_title' => $this->seo->pageTitle('order_cashier'), 'rec' => 'charge',
            'head' => lang('order_cashier'), 'order' => $order, 'payment' => $html,
        ));
    }

    /**
     * 上传线下付款凭证（route=order/cashier/pay_evidence）
     *
     * 失败路径统一指向 cashier（GET），避免 dou_msg.dwt 的 history.go(-1) 回到
     * POST /order/cashier/charge 历史项时触发浏览器原生「确认重新提交表单」对话框。
     *
     * @param Request $request
     * @return Response
     */
    public function payEvidence(Request $request)
    {
        $resp = $this->assertLogin($request);
        if ($resp) {
            return $resp;
        }

        $orderSn = $request->digits('order_sn', '', 'post');
        $paymentSn = (string) $request->post('payment_sn', '');
        $userId = auth('front')->id();
        $order = DB::table('order')->where('order_sn', $orderSn)->where('user_id', $userId)->find();
        if (!$order) {
            return redirect(route('order.user'));
        }

        $cashierUrl = route('order.cashier', array(), array('query' => array('order_sn' => $orderSn)));

        if (empty($_FILES['pay_evidence']['name'])) {
            return message()->respond(lang('order_pay_evidence_cue'), $cashierUrl);
        }

        $walletCheck = $this->cashierService->assertPaymentReady($userId, $orderSn, $paymentSn);
        if (empty($walletCheck['ok'])) {
            return message()->respond($walletCheck['msg'], $cashierUrl);
        }

        try {
            $payEvidence = attachment()->store('order', $orderSn, UploadedFile::fromGlobals('pay_evidence'), 'main', AttachmentUploadOptions::create()->withImageWidth(800)->withPrimaryKey('order_sn')->withBusinessField('pay_evidence')->withUploader('user', (int) $userId));
        } catch (DomainException $e) {
            return message()->respond($e->getMessage(), $cashierUrl);
        }

        if (!$this->cashierService->savePayEvidence($userId, $orderSn, $paymentSn, $payEvidence)) {
            return message()->respond(lang('order_payment_invalid', lang('illegal')), $cashierUrl);
        }
        return redirect(route('order.user'));
    }

    /**
     * 货到付款（route=order/cashier/cod）
     *
     * @param Request $request
     * @return Response
     */
    public function cod(Request $request)
    {
        $resp = $this->assertLogin($request);
        if ($resp) {
            return $resp;
        }

        $orderSn = $request->digits('order_sn', '', 'post');
        $paymentSn = (string) $request->post('payment_sn', '');
        $userId = auth('front')->id();
        $order = DB::table('order')->where('order_sn', $orderSn)->where('user_id', $userId)->find();
        if (!$order) {
            return redirect(route('order.user'));
        }

        if (!$this->cashierService->submitCod($userId, $orderSn, $paymentSn)) {
            return message()->respond(lang('order_payment_invalid', lang('illegal')), route('order.user'));
        }
        return redirect(route('order.user'));
    }

    /**
     * 断言当前请求已登录，未登录则跳转（AJAX 请求返回 JSON）。
     *
     * @param Request $request
     * @return Response|null
     */
    private function assertLogin(Request $request)
    {
        if (auth('front') && auth('front')->check()) {
            return;
        }

        $loginUrl = route('user.login');
        if ($request->input('from') === 'js') {
            ApiResponse::throwError(
                ApiCodes::UNAUTHORIZED,
                lang('login_timeout'),
                array(),
                401
            );
        }
        return redirect($loginUrl);
    }

    /**
     * 构建公共布局变量
     *
     * @return array
     */
    protected function layoutVars()
    {
        $cartTotal = 0;
        if (auth('front') && method_exists(auth('front'), 'check') && auth('front')->check()
            && method_exists(auth('front'), 'id')) {
            $userId = (int) auth('front')->id();
            if ($userId > 0) {
                $cartTotal = (int) $this->order->countCartNumber($userId);
            }
        }

        return array(
            'keywords' => $this->seo->keywords(),
            'description' => $this->seo->description(),
            'nav_top_list' => $this->nav->top(),
            'nav_middle_list' => $this->nav->middle(),
            'nav_bottom_list' => $this->nav->bottom(),
            'link_user_center' => $this->buildLinkUserCenter('order'),
            'if_connect_plugin' => plugin()->hasConnect(),
            'code_head' => Config::get('site.code_head', ''),
            'cart_total' => $cartTotal,
        );
    }
}
