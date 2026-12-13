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

namespace Dou\Front\Service\Order;

use Dou\Core\Domain\Currency\CurrencyCatalog;
use Dou\Core\Domain\Order\OrderStatus;
use Dou\Core\Facade\DB;
use Dou\Core\Foundation\Configuration\Config;
use Dou\Core\Foundation\Extension\Module;
use Dou\Core\Infra\Log\Log;
use Dou\Core\Infra\Plugin\PluginClient;
use Dou\Core\Service\BaseService;
use Dou\Core\Service\Coupon\CouponEligibility;
use Dou\Core\Service\Coupon\CouponQuoteService;
use Dou\Core\Service\Order\OrderableModule;
use Dou\Core\Service\Order\OrderService as OrderCore;
use Dou\Core\Service\Pricing\PricingService;
use Dou\Core\Service\User\UserContactQuery;
use Dou\Core\Service\Wallet\WalletService;
use Dou\Core\Support\Num;
use Dou\Core\Support\Util;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 前台结算业务层（结算页数据 / 运费重算 / 优惠券试算 / 下单事务）。
 *
 * 控制器仅负责参数收集与响应格式化，结算与下单的数据库操作与业务规则在此类完成。
 */
class CheckoutService extends BaseService
{
    /** @var OrderCore */
    private $order;

    /** @var WalletService */
    private $wallet;

    /** @var PricingService */
    private $pricingService;

    /** @var CouponEligibility|null */
    private $eligibility;

    /** @var CouponQuoteService|null */
    private $couponQuote;

    /** @var OrderItemValidator */
    private $itemValidator;

    /** @var CheckoutQuoteService */
    private $quoteService;

    /**
     * @param OrderCore $order
     * @param WalletService $wallet 钱包台账服务
     * @param PricingService $pricingService 定价服务
     * @param CouponEligibility|null $eligibility 优惠券资格谓词（单券可用性 / 生效范围金额）；优惠券为可选模块，未安装时容器注入 null
     * @param OrderItemValidator|null $itemValidator 商品校验（加购 / 报价 / 下单共用）
     * @param CheckoutQuoteService|null $quoteService 立即购买报价单签名
     * @param CouponQuoteService|null $couponQuote 优惠券试算
     *
     * 注：可选依赖参数不声明类型，隐式可空参数自 PHP 8.4 起已弃用，
     * 而显式写作 ?Type 需要 PHP 7.1+，会破坏 5.6 兼容。
     */
    public function __construct(
        OrderCore $order,
        WalletService $wallet,
        PricingService $pricingService,
        $eligibility = null,
        $itemValidator = null,
        $quoteService = null,
        $couponQuote = null
    ) {
        $this->order = $order;
        $this->wallet = $wallet;
        $this->pricingService = $pricingService;
        // 容器按类型提示自动注入；去掉类型声明后在此显式恢复同样的解析语义：
        // 类文件缺席（可选模块未安装）时保持 null，否则实例化默认实现。
        if ($eligibility === null && class_exists('Dou\\Core\\Service\\Coupon\\CouponEligibility')) {
            $eligibility = new CouponEligibility();
        }
        $this->eligibility = $eligibility;
        $this->couponQuote = $couponQuote ? $couponQuote : ($eligibility ? new CouponQuoteService($eligibility) : null);
        $this->itemValidator = $itemValidator ? $itemValidator : new OrderItemValidator($order);
        $this->quoteService = $quoteService ? $quoteService : new CheckoutQuoteService();
    }

    /**
     * 立即购买 / 积分 / 套餐：校验并签发报价单（不写 order_cart）。
     *
     * @param int $userId
     * @param string $module
     * @param int $itemId
     * @param int $number
     * @param string $mode 'money' | 'point'
     * @param array $attParams
     * @return array ok=true + quote_token/cart/mode | ok=false + code/msg
     */
    public function prepareQuote($userId, $module, $itemId, $number, $mode, array $attParams = array())
    {
        $result = $this->itemValidator->validate($module, $itemId, $number, $mode, $attParams);
        if (!$result['ok']) {
            return $result;
        }

        $payload = array(
            'uid' => (int) $userId,
            'module' => $result['module'],
            'item_id' => (int) $result['item']['id'],
            'item_number' => (int) $result['number'],
            'attribute' => (string) $result['attribute'],
            'mode' => $result['mode'],
        );

        $quote = $this->order->getQuoteCart((int) $userId, $payload);
        if (!$quote['ok']) {
            return $quote;
        }
        if ($result['mode'] === 'point' && (!$this->isPointCart($quote['cart']) || intval($quote['cart']['order_point']) <= 0)) {
            return array(
                'ok' => false,
                'code' => 'point_not_supported',
                'msg' => lang('order_point_not_supported', lang('order_item_wrong')),
            );
        }

        $payload['quote_amount'] = floatval($quote['cart']['item_amount']);
        if ($result['module'] === 'vip_package') {
            $payload['vip_days'] = (int) $quote['cart']['list'][0]['vip_days'];
        }
        $token = $this->quoteService->issue($payload);
        if ($token === '') {
            return array(
                'ok' => false,
                'code' => 'quote_unavailable',
                'msg' => lang('order_item_wrong'),
            );
        }

        return array(
            'ok' => true,
            'quote_token' => $token,
            'cart' => $quote['cart'],
            'mode' => $result['mode'],
        );
    }

    /**
     * 结算预览（纯函数）：不读写 Session，金额全部按显式入参重算。
     *
     * @param int $userId
     * @param array $source ['type'=>'cart'] | ['type'=>'quote','token'=>'...']
     * @param int $contactId
     * @param string $shippingId
     * @param int $couponId
     * @return array ok=true + cart/shipping_list/shipping_id/coupon_list/coupon_id/amount/mode/source
     *               ok=false + code/msg
     */
    public function preview($userId, array $source, $contactId = 0, $shippingId = '', $couponId = 0)
    {
        $resolved = $this->resolveCheckoutSource((int) $userId, $source, isset($source['mode']) ? $source['mode'] : 'money');
        if (!$resolved['ok']) {
            return $resolved;
        }

        $cart = $resolved['cart'];
        $mode = $resolved['mode'];
        $module = (string) $cart['module'];

        $shippingList = $this->order->getShippingList();
        $shippingId = $module === 'product' ? trim((string) $shippingId) : '';
        if ($module === 'product' && $shippingId === '' && !empty($shippingList)) {
            $shippingId = (string) $shippingList[0]['slug'];
        }

        $shippingConfig = array();
        if ($mode !== 'point' && $module === 'product') {
            $shippingConfig = $this->resolveShippingConfig($shippingId);
            if ($shippingConfig === null) {
                return array(
                    'ok' => false,
                    'code' => 'shipping_invalid',
                    'msg' => lang('order_shipping_invalid', lang('order_shipping_select')),
                );
            }
        } elseif ($shippingId !== '' && $this->resolveShippingConfig($shippingId) === null) {
            return array(
                'ok' => false,
                'code' => 'shipping_invalid',
                'msg' => lang('order_shipping_invalid', lang('order_shipping_select')),
            );
        }

        foreach ($shippingList as $index => $row) {
            $shippingList[$index]['checked'] = isset($row['slug']) && (string) $row['slug'] === $shippingId;
        }

        $couponId = (int) $couponId;
        $couponAmount = 0.0;
        $couponError = '';
        $cartLines = array();
        if ($mode !== 'point' && $this->couponQuote) {
            $cartLines = $this->buildCouponCartLines($cart);
        }

        if ($mode === 'point' || !$this->couponQuote) {
            $couponId = 0;
        } elseif ($couponId > 0) {
            $coupon = $this->loadOwnedValidCoupon($couponId, (int) $userId);
            if (!$coupon) {
                $couponId = 0;
                $couponError = lang('coupon_reason_not_found');
            } else {
                $quote = $this->couponQuote->evaluate($coupon, (int) $userId, $cartLines);
                if (!empty($quote['usable']) && $quote['discount'] > 0) {
                    $couponAmount = (float) $quote['discount'];
                } else {
                    $couponId = 0;
                    $couponError = !empty($quote['reason_text'])
                        ? $quote['reason_text']
                        : lang('order_coupon_invalid', lang('order_item_wrong'));
                }
            }
        }

        $couponList = array();
        if ($this->couponQuote && $mode !== 'point') {
            $couponList = $this->couponQuote->listForCheckout((int) $userId, $cartLines);
        }

        $amount = $this->computeTotals($cart, $mode, $shippingConfig, $couponAmount);
        $checkoutToken = $this->quoteService->issue(array(
            'uid' => (int) $userId,
            'checkout' => $this->checkoutFingerprint($source, $cart, $mode, $shippingId, $couponId, $amount),
        ));
        if ($checkoutToken === '') {
            return array('ok' => false, 'code' => 'quote_unavailable', 'msg' => lang('order_item_wrong'));
        }
        $cart['item_amount_format'] = $amount['item_amount_format'];
        foreach ($cart['list'] as $index => &$item) {
            $item['subtotal'] = $amount['currency_rows'][$index]['format'];
        }
        unset($item);

        return array(
            'ok' => true,
            'cart' => $cart,
            'mode' => $mode,
            'shipping_list' => $shippingList,
            'shipping_id' => $shippingId,
            'coupon_list' => $couponList,
            'coupon_id' => $couponId,
            'coupon_error' => $couponError,
            'amount' => $amount,
            'source' => $resolved['source_type'],
            'checkout_token' => $checkoutToken,
            'checkout_items' => $this->checkoutItems($cart, $mode, $amount),
        );
    }

    /**
     * 解析结算来源：购物车（默认）或报价单。
     *
     * @param int $userId
     * @param array $source
     * @param string $mode 购物车模式（报价单以自己的 mode 为准）
     * @return array ok/code/msg/cart/mode/source_type
     */
    private function resolveCheckoutSource($userId, array $source, $mode)
    {
        $type = isset($source['type']) ? (string) $source['type'] : 'cart';

        if ($type === 'quote') {
            $token = isset($source['token']) ? (string) $source['token'] : '';
            $payload = $this->quoteService->verifyForUser($token, (int) $userId);
            if (!$payload) {
                return array('ok' => false, 'code' => 'quote_invalid', 'msg' => lang('order_quote_invalid'));
            }

            $quote = $this->order->getQuoteCart((int) $userId, $payload);
            if (!$quote['ok']) {
                return $quote;
            }

            $cart = $quote['cart'];
            $quoteMode = $quote['mode'];
            if (isset($cart['module']) && $cart['module'] === 'vip_package'
                && (!isset($payload['vip_days']) || (int) $payload['vip_days'] <= 0
                    || (int) $payload['vip_days'] !== (int) $cart['list'][0]['vip_days'])) {
                return array('ok' => false, 'code' => 'price_changed', 'msg' => lang('order_price_changed'));
            }
            $vipGuard = $this->assertVipPackageCartSingle($cart);
            if ($vipGuard !== null) {
                return $vipGuard;
            }
            if ($quoteMode === 'point' && (!$this->isPointCart($cart) || intval($cart['order_point']) <= 0)) {
                return array(
                    'ok' => false,
                    'code' => 'point_not_supported',
                    'msg' => lang('order_point_not_supported', lang('order_item_wrong')),
                );
            }
            if (isset($payload['quote_amount'])
                && abs(floatval($payload['quote_amount']) - floatval($cart['item_amount'])) > 0.01
            ) {
                return array(
                    'ok' => false,
                    'code' => 'price_changed',
                    'msg' => lang('order_price_changed'),
                    'amount' => floatval($cart['item_amount']),
                );
            }

            return array(
                'ok' => true,
                'cart' => $cart,
                'mode' => $quoteMode,
                'source_type' => 'quote',
            );
        }

        $cart = $this->order->getCart((int) $userId);
        if (!$cart || empty($cart['list'])) {
            $msg = (is_array($cart) && !empty($cart['invalid_list']))
                ? lang('order_cart_invalid_only')
                : lang('order_cart_empty');

            return array('ok' => false, 'code' => 'cart_empty', 'msg' => $msg);
        }

        $vipGuard = $this->assertVipPackageCartSingle($cart);
        if ($vipGuard !== null) {
            return $vipGuard;
        }

        $mode = ((string) $mode === 'point') ? 'point' : 'money';
        if ($mode === 'point' && !$this->isPointCart($cart)) {
            $mode = 'money';
        }

        return array(
            'ok' => true,
            'cart' => $cart,
            'mode' => $mode,
            'source_type' => 'cart',
        );
    }

    /**
     * VIP 套餐只允许单行、单份结算。
     *
     * @param array $cart
     * @return array|null null=通过；否则返回统一错误结构
     */
    private function assertVipPackageCartSingle(array $cart)
    {
        $vipCount = 0;
        foreach ((array) $cart['list'] as $item) {
            if ((string) $item['module'] !== 'vip_package') {
                continue;
            }
            $vipCount++;
            if ((int) $item['number'] !== 1) {
                return array(
                    'ok' => false,
                    'code' => 'package_quantity_invalid',
                    'msg' => lang('order_vip_number_invalid'),
                );
            }
        }
        if ($vipCount > 1) {
            return array(
                'ok' => false,
                'code' => 'package_conflict',
                'msg' => lang('order_vip_number_invalid'),
            );
        }

        return null;
    }

    /**
     * 统一金额计算：预览与下单共用，免邮门槛按「券后商品金额」判定。
     *
     * @param array $cart
     * @param string $mode
     * @param array $shippingConfig
     * @param float $couponAmount
     * @return array
     */
    private function computeTotals(array $cart, $mode, array $shippingConfig, $couponAmount)
    {
        $itemAmount = Num::round(isset($cart['item_amount']) ? $cart['item_amount'] : 0, 2);
        $couponAmount = Num::round($couponAmount, 2);
        if ($couponAmount < 0) {
            $couponAmount = 0.0;
        }
        if ($couponAmount > $itemAmount) {
            $couponAmount = $itemAmount;
        }

        $shippingFee = 0.0;
        $orderAmount = 0.0;
        if ($mode !== 'point') {
            $netItemAmount = Num::round($itemAmount - $couponAmount, 2);
            if ($cart['module'] === 'product') {
                $shippingFee = isset($shippingConfig['fee']) ? Num::round($shippingConfig['fee'], 2) : 0.0;
                if (isset($shippingConfig['free']) && $shippingConfig['free']
                    && $netItemAmount >= floatval($shippingConfig['free'])
                ) {
                    $shippingFee = 0.0;
                }
            }
            $orderAmount = Num::round($netItemAmount + $shippingFee, 2);
        } else {
            $couponAmount = 0.0;
        }

        // 每行先算基准币小计，再按订单币最小单位取整。支付、预览与明细共用这份结果。
        $ctx = currency()->currentContext();
        $ctx['decimals'] = CurrencyCatalog::defaultDecimals($ctx['code']);
        $factor = pow(10, $ctx['decimals']);
        $rate = (float) $ctx['rate'];
        $currencyItemMinor = 0;
        $currencyRows = array();
        foreach ($cart['list'] as $cartRow) {
            $rowPrice = isset($cartRow['sale_price']['value']) ? $cartRow['sale_price']['value'] : $cartRow['price_normal'];
            $rowMinor = (int) round($rowPrice * (int) $cartRow['number'] * $rate * $factor);
            $currencyItemMinor += $rowMinor;
            $currencyRows[] = array(
                'amount' => $rowMinor / $factor,
                'format' => Util::formatCurrency($rowMinor / $factor, $ctx),
            );
        }
        $currencyCouponMinor = $couponAmount > 0 && $itemAmount === $couponAmount
            ? $currencyItemMinor
            : min((int) round($couponAmount * $rate * $factor), $currencyItemMinor);
        $currencyShippingMinor = (int) round($shippingFee * $rate * $factor);
        $currencyShippingFee = $currencyShippingMinor / $factor;
        $currencyItemAmount = $currencyItemMinor / $factor;
        $currencyCouponAmount = $currencyCouponMinor / $factor;
        $currencyOrderAmount = $mode === 'point' ? 0.0 : ($currencyItemMinor - $currencyCouponMinor + $currencyShippingMinor) / $factor;

        return array(
            'item_amount' => $itemAmount,
            'item_amount_format' => Util::formatCurrency($currencyItemAmount, $ctx),
            'shipping_fee' => $shippingFee,
            'shipping_fee_format' => Util::formatCurrency($currencyShippingFee, $ctx),
            'coupon_amount' => $couponAmount,
            'coupon_amount_format' => Util::formatCurrency($currencyCouponAmount, $ctx),
            'order_amount' => $orderAmount,
            'order_amount_format' => Util::formatCurrency($currencyOrderAmount, $ctx),
            'currency_code' => $ctx['code'],
            'currency_rate' => $ctx['rate'],
            'currency_decimal' => $ctx['decimals'],
            'currency_item_amount' => $currencyItemAmount,
            'currency_coupon_amount' => $currencyCouponAmount,
            'currency_shipping_fee' => $currencyShippingFee,
            'currency_order_amount' => $currencyOrderAmount,
            'currency_order_amount_format' => Util::formatCurrency($currencyOrderAmount, $ctx),
            'currency_rows' => $currencyRows,
        );
    }

    /**
     * 生成用户本次确认的商品、金额与配送优惠摘要。
     *
     * @param array $source 结算来源
     * @param array $cart 结算商品
     * @param string $mode 下单模式
     * @param string $shippingId 配送方式
     * @param int $couponId 领用的优惠券
     * @param array $amount 结算金额
     * @return string 摘要
     */
    private function checkoutFingerprint(array $source, array $cart, $mode, $shippingId, $couponId, array $amount)
    {
        return hash('sha256', serialize(array(
            isset($source['token']) ? hash('sha256', (string) $source['token']) : '',
            $this->checkoutItems($cart, $mode, $amount), (string) $shippingId, (int) $couponId, $amount,
        )));
    }

    /**
     * 摘取预览中独立于配送及优惠券的商品内容。
     *
     * @param array $cart 结算商品
     * @param string $mode 下单模式
     * @param array $amount 结算金额
     * @return string 商品摘要
     */
    private function checkoutItems(array $cart, $mode, array $amount)
    {
        $lines = array();
        foreach ($cart['list'] as $item) {
            $lines[] = array((int) $item['id'], (int) $item['item_id'], (int) $item['number'], (string) $item['attribute'],
                (int) $item['point'], (float) $item['sale_price']['value'], (int) $item['vip_days']);
        }

        return hash('sha256', serialize(array($cart['module'], $mode, $lines, $amount['currency_code'], $amount['currency_rate'])));
    }

    /**
     * 加载会员已领取且未核销的单张优惠券完整行（供资格判定 / 抵扣计算）。
     *
     * 仅按「coupon_log 归属 + 未核销」过滤；有效期 / 条件 / 范围 / 首单等资格判定
     * 由 {@see \Dou\Core\Service\Coupon\CouponEligibility} 完成。
     *
     * @param int $couponId
     * @param int $userId
     * @return array|null dou_coupon 行；不属于该会员或已核销时返回 null
     */
    private function loadOwnedValidCoupon($couponId, $userId)
    {
        $couponId = (int) $couponId;
        if ($couponId <= 0) {
            return null;
        }

        $owned = DB::table('coupon_log')
            ->where('user_id', (int) $userId)
            ->where('status', '0')
            ->where('coupon_id', $couponId)
            ->exists();
        if (!$owned) {
            return null;
        }

        return DB::table('coupon')->where('id', $couponId)->find();
    }

    /**
     * 将购物车折算为优惠券资格判定所需的行集合。
     *
     * 行字段：module / category_id / category_ids（自身+祖先）/ item_id / amount。
     *
     * @param array $cart getCart 结果
     * @return array
     */
    private function buildCouponCartLines(array $cart)
    {
        $module = isset($cart['module']) ? (string) $cart['module'] : '';
        $items = (array) (isset($cart['list']) ? $cart['list'] : array());

        $categoryByItem = array();
        if ($module === 'product' && DB::tableExist('product')) {
            $itemIds = array();
            foreach ($items as $item) {
                if (!empty($item['item_id'])) {
                    $itemIds[] = (int) $item['item_id'];
                }
            }
            $itemIds = array_values(array_unique($itemIds));
            if (!empty($itemIds)) {
                foreach ((array) DB::table('product')->whereIn('id', $itemIds)->field('id, category_id')->select() as $row) {
                    $categoryByItem[(int) $row['id']] = (int) $row['category_id'];
                }
            }
        }

        $lines = array();
        foreach ($items as $item) {
            $price = isset($item['sale_price']['value']) && $item['sale_price']['value'] !== ''
                ? (float) $item['sale_price']['value']
                : (float) (isset($item['price_normal']) ? $item['price_normal'] : 0);
            $number = isset($item['number']) ? (int) $item['number'] : 0;
            $itemId = isset($item['item_id']) ? (int) $item['item_id'] : 0;
            $catId = isset($categoryByItem[$itemId]) ? $categoryByItem[$itemId] : 0;

            $lines[] = array(
                'module' => $module,
                'category_id' => $catId,
                'category_ids' => array(),
                'item_id' => $itemId,
                'amount' => $price * $number,
            );
        }

        if (!empty($categoryByItem) && DB::tableExist('product_category')) {
            $parentMap = array();
            foreach ((array) DB::table('product_category')->field('id, parent_id')->select() as $row) {
                $parentMap[(int) $row['id']] = (int) $row['parent_id'];
            }
            foreach ($lines as $index => $line) {
                $lines[$index]['category_ids'] = $this->categoryPath((int) $line['category_id'], $parentMap);
            }
        }

        return $lines;
    }

    /**
     * @param int $categoryId
     * @param array $parentMap
     * @return array
     */
    private function categoryPath($categoryId, array $parentMap)
    {
        $path = array();
        $seen = array();
        $categoryId = (int) $categoryId;
        while ($categoryId > 0 && !isset($seen[$categoryId])) {
            $path[] = $categoryId;
            $seen[$categoryId] = true;
            $categoryId = isset($parentMap[$categoryId]) ? (int) $parentMap[$categoryId] : 0;
        }

        return $path;
    }

    /**
     * 创建订单（幂等入口）。
     *
     * 同一结算标识随订单写入数据库，重试回读原订单。
     *
     * @param int $userId
     * @param array $form
     * @param string $client 支付客户端
     * @return array 下单结果
     */
    public function createOrder($userId, array $form, $client = PluginClient::WEB)
    {
        $userId = (int) $userId;
        $source = isset($form['source']) && is_array($form['source']) ? $form['source'] : array('type' => 'cart');
        if (!empty($form['quote_token'])) {
            $source = array('type' => 'quote', 'token' => (string) $form['quote_token']);
        }
        $sourceType = isset($source['type']) && $source['type'] === 'quote' ? 'quote' : 'cart';
        $token = $sourceType === 'quote' && isset($source['token'])
            ? (string) $source['token']
            : trim(isset($form['submit_token']) ? (string) $form['submit_token'] : '');
        $form['source'] = $source;
        $checkoutKey = hash('sha256', $sourceType . ':' . $token);
        $afterCommit = array();
        try {
            $this->order->runScheduledTasksIfDue();
            $result = DB::transaction(function () use ($userId, $form, $token, $checkoutKey, $client, &$afterCommit) {
                if (!DB::table('user')->where('id', $userId)->lock('FOR UPDATE')->value('id')) {
                    return array('ok' => false, 'code' => 'user_not_found', 'msg' => lang('user_not_found'));
                }
                if ($token === '') {
                    return array('ok' => false, 'code' => 'checkout_changed', 'msg' => lang('order_checkout_changed'));
                }
                $duplicate = $this->duplicateOrderResult($userId, $checkoutKey);

                return $duplicate !== null ? $duplicate : $this->doCreateOrder($userId, $form, $checkoutKey, $client, $afterCommit);
            });
        } catch (\Exception $e) {
            $result = array('ok' => false, 'code' => 'db_error', 'msg' => lang('order_create_failed'), 'error_code' => (int) $e->getCode());
        } catch (\Throwable $e) {
            $result = array('ok' => false, 'code' => 'db_error', 'msg' => lang('order_create_failed'), 'error_code' => (int) $e->getCode());
        }

        $event = empty($result['ok']) ? 'checkout_rejected' : 'checkout_completed';
        $context = array('operator_type' => 'user', 'operator_id' => $userId, 'client' => $client,
            'source' => $sourceType, 'checkout_key' => $checkoutKey);
        if (empty($result['ok'])) {
            $context['reason'] = $result['code'];
            $context['result'] = 'rejected';
            if (isset($result['error_code'])) {
                $context['error_code'] = $result['error_code'];
                unset($result['error_code']);
            }
        } else {
            $context['order_sn'] = $result['order_sn'];
            $context['result'] = empty($result['duplicate']) ? 'created' : 'replayed';
            foreach ($afterCommit as $callback) {
                $callback();
            }
        }
        Log::orderEvent($event, $context, isset($context['error_code']) ? 'error' : 'info');

        return $result;
    }

    /**
     * 重复提交时回读已创建的订单。
     *
     * @param int $userId
     * @param string $checkoutKey 结算标识摘要
     * @return array|null null 表示订单不存在
     */
    private function duplicateOrderResult($userId, $checkoutKey)
    {
        $order = DB::table('order')
            ->where('checkout_key', $checkoutKey)
            ->where('user_id', (int) $userId)
            ->find();
        if (!is_array($order)) {
            return null;
        }

        $ctx = currency()->contextForOrder($order);
        $orderAmount = currency()->orderAmount($order);

        return array(
            'ok' => true,
            'duplicate' => true,
            'order_sn' => (string) $order['order_sn'],
            'order_amount' => $orderAmount,
            'order_amount_format' => Util::formatCurrency($orderAmount, $ctx),
            'order_point' => intval($order['order_point']),
            'mode' => (string) $order['mode'],
        );
    }

    /**
     * 创建订单（事务）
     *
     * @param int $userId
     * @param array $form keys: contact_id, shipping_id, mode, coupon_id(int), postcode, source, quote_token
     * @param string $checkoutKey 结算标识摘要
     * @param string $client 支付客户端
     * @param array $afterCommit 提交后执行的联动
     * @return array ok=true + order_sn/order_amount/order_amount_format/order_point/mode
     *               ok=false + code/msg
     */
    private function doCreateOrder($userId, array $form, $checkoutKey, $client, array &$afterCommit)
    {
        $contactId = isset($form['contact_id']) ? (int) $form['contact_id'] : 0;
        $shippingId = isset($form['shipping_id']) ? trim((string) $form['shipping_id']) : '';
        if ($shippingId === '0') {
            $shippingId = '';
        }
        $mode = isset($form['mode']) ? (string) $form['mode'] : 'money';
        $couponId = isset($form['coupon_id']) ? (int) $form['coupon_id'] : 0;
        $postcode = isset($form['postcode']) ? $form['postcode'] : '';

        $mode = ($mode === 'point') ? 'point' : 'money';

        $source = isset($form['source']) && is_array($form['source']) ? $form['source'] : array();
        if (empty($source) && !empty($form['quote_token'])) {
            $source = array('type' => 'quote', 'token' => (string) $form['quote_token']);
        }
        $resolved = $this->resolveCheckoutSource((int) $userId, $source, $mode);
        if (!$resolved['ok']) {
            return $resolved;
        }

        $cart = $resolved['cart'];
        $mode = $resolved['mode'];
        $sourceType = $resolved['source_type'];
        $module = (string) $cart['module'];
        if (!OrderableModule::allows($module)) {
            return array('ok' => false, 'code' => 'product_not_exist', 'msg' => lang('product_not_exist'));
        }

        // 订单币结算快照：展示币来自当前语言，基准币来自系统设置
        $currencyCtx = currency()->currentContext();

        $currencyCtx['decimals'] = CurrencyCatalog::defaultDecimals($currencyCtx['code']);

        $orderPoint = intval($cart['order_point']);
        if ($mode === 'point' && (!$this->isPointCart($cart) || $orderPoint <= 0)) {
            return array(
                'ok' => false,
                'code' => 'point_not_supported',
                'msg' => lang('order_point_not_supported', lang('order_item_wrong')),
            );
        }

        $addTime = date('Y-m-d H:i:s');

        // 收货人信息
        $userContact = DB::table('user_contact')
            ->where('id', $contactId)
            ->where('user_id', $userId)
            ->find();
        $contact = UserContactQuery::displayName((array) $userContact);
        $phone = isset($userContact['phone']) ? $userContact['phone'] : '';
        $address = (user() && !empty($userContact)) ? user()->addressFull($userContact) : '';
        // 表单未单独提交邮编时取收货地址本中的邮编，避免订单地址快照永远为空
        if ($postcode === '' && isset($userContact['postcode'])) {
            $postcode = (string) $userContact['postcode'];
        }

        // 商品订单（非一键购买）必须有属于当前会员的收货地址；此校验同时覆盖 API 下单
        if ($module === 'product' && !Config::get('param.order_quick_buy')
            && (!$userContact || $contact === '' || $phone === '' || trim((string) $address) === '')
        ) {
            return array('ok' => false, 'code' => 'contact_invalid', 'msg' => lang('order_consignee_wrong'));
        }

        // 配送方式：积分订单运费为 0，但仍保留用户选择的配送方式（积分商品可能是实物）；
        // 商品订单（money 模式）必须选择有效的 shipping 插件
        $shippingConfig = array();
        if ($mode !== 'point') {
            if ($module !== 'product') {
                if ($shippingId !== '' && $this->resolveShippingConfig($shippingId) === null) {
                    return array('ok' => false, 'code' => 'shipping_invalid', 'msg' => lang('order_shipping_invalid', lang('order_shipping_select')));
                }
                $shippingId = '';
            } else {
                $shippingConfig = $this->resolveShippingConfig($shippingId);
                if ($shippingConfig === null) {
                    return array('ok' => false, 'code' => 'shipping_invalid', 'msg' => lang('order_shipping_invalid', lang('order_shipping_select')));
                }
            }
        } else {
            // 积分订单允许空配送，也允许选择有效配送方式；非法非空值仍拒绝
            if ($shippingId !== '' && $this->resolveShippingConfig($shippingId) === null) {
                return array('ok' => false, 'code' => 'shipping_invalid', 'msg' => lang('order_shipping_invalid', lang('order_shipping_select')));
            }
            if ($module !== 'product') {
                $shippingId = '';
            }
        }

        // 库存快速校验（事务内会再以产品行锁复核一次）
        foreach ($cart['list'] as $item) {
            $checkStock = $this->order->checkStock($module, $item['item_id'], $item['number']);
            if ($checkStock['code'] !== 'without_limit') {
                return array('ok' => false, 'code' => 'stock_error', 'msg' => $item['name'] . $checkStock['msg']);
            }
        }

        $user = DB::table('user')->where('id', $userId)->find();
        if (!$user) {
            return array('ok' => false, 'code' => 'user_not_found', 'msg' => lang('user_not_found'));
        }

        // 价格防篡改验证
        $recalculatedAmount = 0.0;
        $priceChangedItems = array();
        $couponCartLines = array();
        $categoryParentMap = array();
        if ($module === 'product' && DB::tableExist('product_category')) {
            foreach ((array) DB::table('product_category')->field('id, parent_id')->select() as $categoryRow) {
                $categoryParentMap[(int) $categoryRow['id']] = (int) $categoryRow['parent_id'];
            }
        }
        foreach ($cart['list'] as $item) {
            $product = DB::table($module)->where('id', $item['item_id'])->find();
            if (!$product) {
                return array('ok' => false, 'code' => 'product_not_exist', 'msg' => lang('product_not_exist'));
            }
            if ($module === 'vip_package' && (!isset($item['vip_days']) || (int) $item['vip_days'] <= 0
                || (int) $item['vip_days'] !== (int) $product['day'])) {
                // 报价后权益变化与价格变化同样要求重新确认，不能按旧报价收款。
                return array('ok' => false, 'code' => 'price_changed', 'msg' => lang('order_price_changed'));
            }
            if (!OrderableModule::isPublished($module, $product)) {
                return array(
                    'ok' => false,
                    'code' => 'off_shelf',
                    'msg' => $item['name'] . lang('order_item_off_shelf'),
                );
            }

            $salePrice = $this->pricingService->salePrice($module, $item['item_id'], $userId);
            $priceChange = 0.0;

            if (!empty($item['attribute']) && Config::get('features.attribute', false)) {
                foreach (explode('_', $item['attribute']) as $valueId) {
                    $attrValue = DB::table('attribute_value')
                        ->where('id', intval($valueId))
                        ->where('item_id', $item['item_id'])
                        ->find();
                    if ($attrValue) {
                        $priceChange += floatval($attrValue['price_change']);
                    } else {
                        return array('ok' => false, 'code' => 'invalid_attribute', 'msg' => lang('attribute_invalid'));
                    }
                }
            }

            $finalPrice = ($salePrice ? $salePrice['value'] : floatval($product['price'])) + $priceChange;
            if ($mode !== 'point' && $finalPrice <= 0) {
                return array(
                    'ok' => false,
                    'code' => 'price_invalid',
                    'msg' => $item['name'] . lang('order_price_invalid', lang('order_item_wrong')),
                );
            }

            $oldPrice = isset($item['sale_price']['value']) ? $item['sale_price']['value'] : $item['price_normal'];
            if (abs($finalPrice - $oldPrice) >= 0.005) {
                $priceChangedItems[] = $item['name'];
            }
            $recalculatedAmount += $finalPrice * $item['number'];

            $categoryId = ($module === 'product' && isset($product['category_id'])) ? (int) $product['category_id'] : 0;
            $couponCartLines[] = array(
                'module' => $module,
                'category_id' => $categoryId,
                'category_ids' => $this->categoryPath($categoryId, $categoryParentMap),
                'item_id' => (int) $item['item_id'],
                'amount' => $finalPrice * $item['number'],
            );
        }

        if (!empty($priceChangedItems) || abs($recalculatedAmount - $cart['item_amount']) >= 0.005) {
            $msg = !empty($priceChangedItems)
                ? lang('order_price_changed') . '：' . implode('、', $priceChangedItems)
                : lang('order_price_changed');
            return array('ok' => false, 'code' => 'price_changed', 'msg' => $msg);
        }

        // 订单号在事务外生成，积分扣减时需要；user_sn 取自上方已按 $userId 查到的 $user 行，
        // 避免在跨壳复用本服务时回查 auth('front')（API shell 只注册 api guard 会 fail-fast）。
        $userSn = isset($user['user_sn']) ? (string) $user['user_sn'] : '';
        $orderSn = $this->order->createOrderSn($userSn);

        try {
            DB::beginTransaction();

            $couponAmount = 0.0;
            $coupon = null;

            // 优惠券：单券模式，校验可用性后核销 + 写明细；积分订单不使用优惠券
            if ($mode !== 'point' && $couponId > 0 && $this->couponQuote) {
                $coupon = $this->loadOwnedValidCoupon($couponId, $userId);
                $quote = $coupon
                    ? $this->couponQuote->evaluate($coupon, $userId, $couponCartLines)
                    : array('usable' => false, 'reason_text' => lang('coupon_reason_not_found'), 'discount' => 0.0);

                if (empty($quote['usable']) || $quote['discount'] <= 0) {
                    DB::rollback();
                    return array(
                        'ok' => false,
                        'code' => 'coupon_invalid',
                        'msg' => !empty($quote['reason_text'])
                            ? $quote['reason_text']
                            : lang('order_coupon_invalid', lang('order_item_wrong')),
                    );
                }

                $couponAmount = (float) $quote['discount'];
            } else {
                $couponId = 0;
            }

            $totals = $this->computeTotals($cart, $mode, $shippingConfig, $couponAmount);
            $confirmation = $this->quoteService->verifyForUser(isset($form['checkout_token']) ? $form['checkout_token'] : '', $userId);
            $fingerprint = $this->checkoutFingerprint($source, $cart, $mode, $shippingId, $couponId, $totals);
            if (!is_array($confirmation) || empty($confirmation['checkout']) || !hash_equals($confirmation['checkout'], $fingerprint)) {
                DB::rollback();
                return array('ok' => false, 'code' => 'checkout_changed', 'msg' => lang('order_checkout_changed'));
            }

            $couponAmount = $totals['coupon_amount'];
            $shippingFee = $totals['shipping_fee'];
            $orderAmount = $totals['order_amount'];
            $storedItemAmount = ($mode === 'point') ? 0 : Num::round($totals['item_amount'] - $couponAmount, 2);
            $currencyCouponAmount = $totals['currency_coupon_amount'];
            $currencyShippingFee = $totals['currency_shipping_fee'];
            $currencyItemAmount = $mode === 'point' ? 0.0 : Num::round($totals['currency_item_amount'] - $currencyCouponAmount, $currencyCtx['decimals']);
            $currencyOrderAmount = $totals['currency_order_amount'];
            if ($orderAmount > 0 && $currencyOrderAmount <= 0) {
                DB::rollback();
                return array('ok' => false, 'code' => 'payment_amount_too_small', 'msg' => lang('order_payment_amount_too_small'));
            }

            // 分销奖励比例（积分订单不产生分销奖励）
            $directReward = 0;
            $indirectReward = 0;
            if ($mode !== 'point') {
                $distributionSvc = Module::make('distribution');
                if ($distributionSvc) {
                    $directReward = $distributionSvc->rewardPercent('direct', $user['direct_user_id']);
                    $indirectReward = $distributionSvc->rewardPercent('indirect', $user['indirect_user_id']);
                }
            }

            // 库存锁定前以产品行锁复核（同一商品多规格行先合并数量），避免并发结算超卖
            $trackStock = Config::get('site.stock', false) && DB::fieldExist($module, 'stock');
            if ($trackStock) {
                $requiredByItem = array();
                $itemNameById = array();
                foreach ($cart['list'] as $item) {
                    $itemId = intval($item['item_id']);
                    $requiredByItem[$itemId] = isset($requiredByItem[$itemId])
                        ? $requiredByItem[$itemId] + intval($item['number'])
                        : intval($item['number']);
                    $itemNameById[$itemId] = $item['name'];
                }
                ksort($requiredByItem);

                foreach ($requiredByItem as $itemId => $requiredNumber) {
                    $productRow = DB::table($module)
                        ->where('id', $itemId)
                        ->lock('FOR UPDATE')
                        ->field('id,stock')
                        ->find();
                    if (!$productRow) {
                        DB::rollback();
                        return array('ok' => false, 'code' => 'product_not_exist', 'msg' => lang('product_not_exist'));
                    }
                }
                foreach ($requiredByItem as $itemId => $requiredNumber) {
                    // realTimeStock 恒 >= 0，库存被并发扣到 0 时同样必须拦截，不能按 stock 真值短路
                    if ($requiredNumber > $this->order->realTimeStock($module, $itemId, true)) {
                        DB::rollback();
                        return array('ok' => false, 'code' => 'stock_error', 'msg' => $itemNameById[$itemId] . lang('order_out_stock'));
                    }
                }
            }

            // 需要在线支付的订单必须至少有一种可用支付方式，避免落单后收银台为空
            if ($currencyOrderAmount > 0 && empty($this->order->getPaymentList($currencyCtx['code'], $module, $client))) {
                DB::rollback();

                return array(
                    'ok' => false,
                    'code' => 'payment_unavailable',
                    'msg' => lang('order_payment_currency_unsupported', lang('order_payment_invalid', lang('illegal'))),
                );
            }

            if ($mode === 'point' && !$this->wallet->createPoint($userId, 'exchange', -$orderPoint, $orderSn)) {
                DB::rollback();
                return array('ok' => false, 'code' => 'point_not_enough', 'msg' => lang('point_not_enough'));
            }

            $couponLogId = 0;
            if ($coupon !== null) {
                $couponLogId = (int) DB::table('coupon_log')
                    ->where('coupon_id', $couponId)
                    ->where('user_id', $userId)
                    ->where('status', '0')
                    ->order('id ASC')
                    ->value('id');
                $affected = $couponLogId > 0 ? DB::table('coupon_log')
                    ->where('id', $couponLogId)
                    ->where('status', '0')
                    ->data(array('used_at' => $addTime, 'order_sn' => $orderSn, 'status' => '1'))
                    ->update() : false;
                if (!$affected) {
                    DB::rollback();
                    return array('ok' => false, 'code' => 'coupon_invalid', 'msg' => lang('order_coupon_invalid', lang('order_item_wrong')));
                }
            }

            // 付款后需联动的模块：config/module.php 的 link_order_item 为模块键清单，
            // 商品表名去掉 _package 后缀即其模块键（vip_package → vip / authorize → authorize）。
            $linkModuleKey = str_replace('_package', '', $module);
            $itemLinkStatus = in_array($linkModuleKey, (array) Config::get('module.link_order_item'), true) ? 1 : 0;

            DB::table('order')->data(array(
                'order_sn' => $orderSn,
                'checkout_key' => $checkoutKey,
                'currency_code' => $currencyCtx['code'],
                'base_currency_code' => $currencyCtx['base_code'],
                'currency_rate' => $currencyCtx['rate'],
                'currency_decimal' => $currencyCtx['decimals'],
                'base_currency_decimal' => $currencyCtx['base_decimals'],
                'user_id' => $userId,
                'direct_user_id' => $user['direct_user_id'],
                'indirect_user_id' => $user['indirect_user_id'],
                'mode' => $mode,
                'module' => $module,
                'contact_id' => $contactId,
                'shipping_id' => $shippingId,
                'item_amount' => $storedItemAmount,
                'currency_item_amount' => $currencyItemAmount,
                'currency_coupon_amount' => $currencyCouponAmount,
                'shipping_fee' => $shippingFee,
                'currency_shipping_fee' => $currencyShippingFee,
                'order_amount' => $orderAmount,
                'currency_order_amount' => $currencyOrderAmount,
                'order_point' => $orderPoint,
                'direct_reward' => $directReward ? $directReward : 0,
                'indirect_reward' => $indirectReward ? $indirectReward : 0,
                'item_link_status' => $itemLinkStatus,
                'created_at' => $addTime,
            ))->insert();

            $orderId = (int) DB::insertId();
            if ($orderId <= 0) {
                DB::rollback();

                return array('ok' => false, 'code' => 'order_create_failed', 'msg' => lang('order_item_wrong'));
            }
            // 仅对库存表中带 stock 字段的模块加锁，与付款时的库存扣减口径保持一致
            $stockLock = $trackStock ? 1 : 0;

            foreach ($cart['list'] as $index => $item) {
                $catId = $module === 'product'
                    ? (int) DB::table($module)->where('id', $item['item_id'])->value('category_id')
                    : 0;
                $salePriceData = $item['sale_price'];
                $currencyRowAmount = $totals['currency_rows'][$index]['amount'];
                DB::table('order_item')->data(array(
                    'user_id' => $userId,
                    'direct_user_id' => $user['direct_user_id'],
                    'indirect_user_id' => $user['indirect_user_id'],
                    'order_id' => $orderId,
                    'module' => $module,
                    'category_id' => $catId,
                    'item_id' => $item['item_id'],
                    'name' => $item['name'],
                    'price' => $item['price_normal'],
                    'currency_price' => currency()->fromBase($item['price_normal'], $currencyCtx),
                    'sale_price' => $salePriceData['value'],
                    'currency_sale_price' => currency()->fromBase($salePriceData['value'], $currencyCtx),
                    'currency_row_amount' => $currencyRowAmount,
                    'sale_price_type' => $salePriceData['type'],
                    'point' => $item['point'],
                    'direct_reward' => $directReward ? $directReward : 0,
                    'indirect_reward' => $indirectReward ? $indirectReward : 0,
                    'item_number' => $item['number'],
                    'attribute' => $item['attribute'],
                    'attribute_name' => $item['attribute_name'],
                    'snapshot' => $module === 'vip_package'
                        ? \Dou\Core\Service\Vip\VipOrderSnapshot::encode($item['vip_days']) : null,
                    'stock_lock' => $stockLock,
                    'created_at' => $addTime,
                ))->insert();
                if (DB::insertId() <= 0) {
                    DB::rollback();

                    return array('ok' => false, 'code' => 'order_create_failed', 'msg' => lang('order_item_wrong'));
                }
            }

            // 收货地址快照：下单瞬间冻结到 order_address（与会员地址本解耦，已脱离 dou_order 平拍）。
            DB::table('order_address')->data(array(
                'order_id' => $orderId,
                'user_id' => $userId,
                'contact_name' => $contact,
                'phone' => $phone,
                'id_card' => isset($userContact['id_card']) ? (string) $userContact['id_card'] : '',
                'country' => isset($userContact['country']) ? (string) $userContact['country'] : '',
                'province' => isset($userContact['province']) ? (string) $userContact['province'] : '',
                'city' => isset($userContact['city']) ? (string) $userContact['city'] : '',
                'district' => isset($userContact['district']) ? (string) $userContact['district'] : '',
                'address' => $address,
                'postcode' => $postcode,
                'created_at' => $addTime,
            ))->insert();
            if (DB::insertId() <= 0) {
                DB::rollback();

                return array('ok' => false, 'code' => 'order_create_failed', 'msg' => lang('order_item_wrong'));
            }

            // 优惠券明细：单券模式下写入一行 order_coupon（已脱离 dou_order.coupon_id/coupon_amount 平拍）。
            if ($couponLogId > 0) {
                DB::table('order_coupon')->data(array(
                    'order_id' => $orderId,
                    'coupon_id' => $couponId,
                    'coupon_log_id' => $couponLogId,
                    'amount' => $couponAmount,
                    'currency_amount' => $currencyCouponAmount,
                    'type' => isset($coupon['type']) ? (string) $coupon['type'] : '',
                    'created_at' => $addTime,
                ))->insert();
                if (DB::insertId() <= 0) {
                    DB::rollback();

                    return array('ok' => false, 'code' => 'order_create_failed', 'msg' => lang('order_item_wrong'));
                }
            }

            // 购物车来源：事务内按本次下单快照的行 id 删除，避免误删并发加购的新行
            if ($sourceType === 'cart') {
                $cartIds = array();
                foreach ($cart['list'] as $cartItem) {
                    if (!empty($cartItem['id'])) {
                        $cartIds[] = intval($cartItem['id']);
                    }
                }
                if (!empty($cartIds)) {
                    $deleted = DB::table('order_cart')
                        ->where('user_id', (int) $userId)
                        ->whereIn('id', $cartIds)
                        ->delete();
                    if ($deleted !== count($cartIds)) {
                        DB::rollback();
                        return array('ok' => false, 'code' => 'checkout_changed', 'msg' => lang('order_checkout_changed'));
                    }
                }
            }

            // 零应付订单与扣库存同事务落地，通知和权益联动在外层提交后执行。
            if ($currencyOrderAmount == 0 && !$this->order->changeStatus($orderSn, OrderStatus::PAID, $afterCommit)) {
                DB::rollback();
                return array('ok' => false, 'code' => 'order_finalize_failed', 'msg' => lang('order_item_wrong'));
            }

            DB::commit();

            return array(
                'ok' => true,
                'order_sn' => $orderSn,
                'order_amount' => $currencyOrderAmount,
                'order_amount_format' => Util::formatCurrency($currencyOrderAmount, $currencyCtx),
                'order_point' => $orderPoint,
                'mode' => $mode,
            );
        } catch (\Exception $e) {
            DB::rollback();

            throw $e;
        } catch (\Throwable $e) {
            DB::rollback();
            throw $e;
        }
    }

    /**
     * 购物车是否满足积分兑换条件（所有条目 point > 0 且积分功能开启）。
     *
     * @param array $cart getCart 结果
     * @return bool
     */
    private function isPointCart(array $cart)
    {
        if (!Config::get('features.point', false) || empty($cart['list'])) {
            return false;
        }

        foreach ($cart['list'] as $item) {
            if (!isset($item['point']) || intval($item['point']) <= 0) {
                return false;
            }
        }

        return intval(isset($cart['order_point']) ? $cart['order_point'] : 0) > 0;
    }

    /**
     * 解析配送插件配置；非法 slug 返回 null，无配送插件且 slug 为空时返回空数组。
     *
     * @param string $slug
     * @return array|null
     */
    private function resolveShippingConfig($slug)
    {
        $slug = trim((string) $slug);
        if ($slug === '0') {
            $slug = '';
        }
        $hasShipping = plugin()->isAvailable() && plugin()->valueByGroup('shipping', 'slug');

        if ($slug === '') {
            return $hasShipping ? null : array();
        }

        $plugin = plugin()->getWithConfig($slug);
        if (!is_array($plugin)
            || !isset($plugin['plugin_group'])
            || (string) $plugin['plugin_group'] !== 'shipping'
        ) {
            return null;
        }

        return (isset($plugin['config']) && is_array($plugin['config'])) ? $plugin['config'] : array();
    }
}
