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

namespace Dou\Admin\Service\Aftersale;

use Dou\Admin\Model\Aftersale\Aftersale;
use Dou\Core\Domain\Aftersale\AftersaleStatus;
use Dou\Core\Domain\Aftersale\AftersaleType;
use Dou\Core\Domain\Order\OrderPolicy;
use Dou\Core\Facade\DB;
use Dou\Core\Foundation\Exception\DomainException;
use Dou\Core\Foundation\Exception\RedirectException;
use Dou\Core\Service\Aftersale\AftersaleRefundDispatcher;
use Dou\Core\Service\Aftersale\AftersaleService as AftersaleCore;
use Dou\Core\Service\BaseService;
use Dou\Core\Support\Arr;
use Dou\Core\Support\Check;
use Dou\Core\Support\Util;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 后台售后业务（route=aftersale/...）
 */
class AftersaleService extends BaseService
{
    /** @var AftersaleCore */
    private $lib;

    /** @var AftersaleRefundDispatcher */
    private $dispatcher;

    /**
     * @param AftersaleCore $lib
     * @param AftersaleRefundDispatcher $dispatcher 售后退款派发 / 网关退款收尾
     */
    public function __construct(AftersaleCore $lib, AftersaleRefundDispatcher $dispatcher)
    {
        $this->lib = $lib;
        $this->dispatcher = $dispatcher;
    }

    /**
     * 同步 SESSION 筛选条件到当前请求合并结果。
     *
     * @param array $merged 调用方从 Request::all() 取好后显式传入
     * @return array
     */
    private function mergeAdminListSessionInput(array $merged)
    {
        if (!empty($merged['key'])) {
            $_SESSION['req'] = $merged;
        } else {
            if (isset($merged['menu'])) {
                unset($_SESSION['req']);
            }
            if (!empty($_SESSION['req']) && is_array($_SESSION['req'])) {
                foreach ($_SESSION['req'] as $key => $value) {
                    $merged[$key] = $value;
                }
            }
        }
        return $merged;
    }

    /**
     * 后台售后列表页数据
     *
     * @param array $rawInput 调用方从 Request::all() 取好后显式传入（合并 SESSION 缓存的筛选条件）
     * @return array aftersale_list, pager, req
     */
    public function buildAftersaleListData(array $rawInput)
    {
        $req = $this->mergeAdminListSessionInput($rawInput);

        $rawSn = Arr::get($req, 'aftersale_sn', '');
        $aftersale_sn = Check::number($rawSn) ? $rawSn : '';
        $time_start = isset($req['time_start']) ? trim($req['time_start']) : '';
        $time_end = isset($req['time_end']) ? trim($req['time_end']) : '';

        $page_url = route('admin.aftersale');
        if ($aftersale_sn !== '') {
            $page_url .= '&aftersale_sn=' . $aftersale_sn;
        }
        if ($time_start !== '') {
            $page_url .= '&time_start=' . $time_start;
        }
        if ($time_end !== '') {
            $page_url .= '&time_end=' . $time_end;
        }

        $page = Check::number(Arr::get($req, 'page', ''))
            ? (int) $req['page'] : 1;
        $result = Aftersale::filterByAftersaleSn($aftersale_sn)
            ->filterByTimeStart($time_start)
            ->filterByTimeEnd($time_end)
            ->applyDefaultOrder()
            ->paginate(25, $page, Util::normalizeQueryString($page_url));

        $orderIdsByAftersale = array();
        $userIds = array();
        foreach ($result['list'] as $model) {
            $orderIdsByAftersale[(int) $model->getRawAttribute('id')] = (int) $model->getRawAttribute('order_id');
            $userIds[] = (int) $model->getRawAttribute('user_id');
        }
        $orders = array();
        $users = array();
        $orderItems = array();
        $appliedItems = array();
        if ($orderIdsByAftersale) {
            $orderIds = array_values(array_unique($orderIdsByAftersale));
            $orders = array_column((array) DB::table('order')->whereIn('id', $orderIds)->select(), null, 'id');
            $users = array_column((array) DB::table('user')->field('id, user_sn, email')
                ->whereIn('id', array_values(array_unique($userIds)))->select(), null, 'id');
            $items = DB::table('order_item')->whereIn('order_id', $orderIds)->order('id DESC')->select();
            foreach ((array) $items as $item) {
                $orderItems[(int) $item['order_id']][] = $item;
            }
            $appliedItems = $this->lib->getAppliedItemsMap($orderIdsByAftersale, $orders, $orderItems);
        }

        $aftersale_list = array();
        foreach ($result['list'] as $model) {
            $row = $model->toArray();
            $orderId = (int) $row['order_id'];
            $userId = (int) $row['user_id'];

            $order = array(
                'order_id' => $orderId,
                'order_sn' => '',
                'order_amount' => '',
                'shipped_at' => '',
                'product' => array('name' => ''),
            );
            if (isset($orders[$orderId])) {
                $order['order_sn'] = $orders[$orderId]['order_sn'];
                $order['order_amount'] = $orders[$orderId]['order_amount'];
                $shippingTs = !empty($orders[$orderId]['shipped_at']) ? strtotime($orders[$orderId]['shipped_at']) : 0;
                $order['shipped_at'] = $shippingTs ? date('Y-m-d', $shippingTs) : '';
                if (!empty($orderItems[$orderId])) {
                    $firstItem = end($orderItems[$orderId]);
                    $order['product']['name'] = $firstItem['name'] ? $firstItem['name'] : '';
                }
            }

            $user = isset($users[$userId]) ? $users[$userId] : null;
            if (is_array($user)) {
                $user['user_id'] = $userId;
            }

            $statusRaw = $model->getRawAttribute('status');
            $statusFmt = language()->dataLangFormat('aftersale_status_', $statusRaw);
            $aftersaleId = (int) $row['id'];
            $refundedAmount = (float) $row['refunded_amount'];
            $aftersaleCtx = currency()->contextForAftersale($row);
            $aftersale_list[] = array(
                'id' => $row['id'],
                'aftersale_sn' => $row['aftersale_sn'],
                'order' => $order,
                'user' => $user,
                'currency_code' => $aftersaleCtx['code'],
                'aftersale_money' => $refundedAmount > 0 ? Util::formatCurrency($refundedAmount, $aftersaleCtx) : '无退款',
                'item_list' => isset($appliedItems[$aftersaleId]) ? $appliedItems[$aftersaleId] : array(),
                'reason' => $row['reason'],
                'status' => array(
                    'value' => isset($statusFmt['value']) ? $statusFmt['value'] : $statusRaw,
                    'format' => Arr::get($statusFmt, 'format', ''),
                    'class' => '',
                ),
                'is_handle' => ((string) $statusRaw !== AftersaleStatus::PENDING),
                'created_at' => $row['created_at'],
            );
        }

        return array(
            'aftersale_list' => $aftersale_list,
            'pager' => $result['pager'],
            'req' => array(
                'aftersale_sn' => Arr::get($req, 'aftersale_sn', ''),
                'time_start' => $time_start,
                'time_end' => $time_end,
            ),
        );
    }

    /**
     * 详情页数据（含解锁标记）
     *
     * @param string $aftersale_id
     * @param string $unlock
     * @return array|null
     */
    public function buildAftersaleViewData($aftersale_id, $unlock)
    {
        if ($aftersale_id === '' || $aftersale_id === null) {
            return null;
        }

        $aftersaleModel = Aftersale::find(intval($aftersale_id));
        $aftersale = $aftersaleModel ? $aftersaleModel->getAttributes() : null;
        if (!$aftersale) {
            return null;
        }

        $aftersaleId = (int) $aftersale['id'];
        $aftersale['id'] = $aftersaleId;
        $statusRaw = (string) $aftersale['status'];
        $typeRaw = (string) $aftersale['type'];
        $refundedAmount = (float) $aftersale['refunded_amount'];
        $approvedAmount = (float) $aftersale['approved_amount'];
        $applyAmount = (float) $aftersale['apply_amount'];

        $aftersale['status_raw'] = $statusRaw;
        $aftersale['type_raw'] = $typeRaw;
        $aftersale['type_format'] = AftersaleType::isValid($typeRaw)
            ? lang('aftersale_type_' . $typeRaw)
            : lang('aftersale_type_refund_only');
        $aftersale['requires_return'] = AftersaleType::requiresReturn($typeRaw);
        $aftersale['whole_order'] = ($typeRaw === AftersaleType::CANCEL_ORDER);

        // 表单回填默认值：审核额优先，否则申请额（金额口径为订单币）
        $aftersaleCtx = currency()->contextForAftersale($aftersale);
        $aftersale['currency_code'] = $aftersaleCtx['code'];
        $aftersale['approve_default'] = $approvedAmount > 0 ? $approvedAmount : $applyAmount;
        $aftersale['apply_amount_format'] = Util::formatCurrency($applyAmount, $aftersaleCtx);
        $aftersale['approved_amount_format'] = $approvedAmount > 0 ? Util::formatCurrency($approvedAmount, $aftersaleCtx) : lang('none');
        $aftersale['refunded_amount_format'] = $refundedAmount > 0 ? Util::formatCurrency($refundedAmount, $aftersaleCtx) : lang('none');

        $statusFmt = language()->dataLangFormat('aftersale_status_', $statusRaw);
        $aftersale['status'] = array(
            'value' => isset($statusFmt['value']) ? $statusFmt['value'] : $statusRaw,
            'format' => Arr::get($statusFmt, 'format', ''),
        );
        $aftersale['created_at'] = date('Y-m-d H:i:s', strtotime($aftersale['created_at']));

        $aftersale['order'] = DB::table('order')
            ->field('order_sn, order_amount, shipped_at')
            ->where('id', intval($aftersale['order_id']))
            ->find();
        if (!$aftersale['order']) {
            return null;
        }
        $aftersale['order']['order_id'] = (int) $aftersale['order_id'];
        $aftersale['order']['order_amount_format'] = Util::formatBasePrice($aftersale['order']['order_amount']);
        if (!empty($aftersale['order']['shipped_at'])) {
            $aftersale['order']['shipped_at'] = date('Y-m-d', strtotime($aftersale['order']['shipped_at']));
        }

        $aftersale['user'] = DB::table('user')
            ->field('id, user_sn, email')
            ->where('id', intval($aftersale['user_id']))
            ->find();
        if (is_array($aftersale['user'])) {
            $aftersale['user']['user_id'] = (int) $aftersale['user_id'];
        }

        $aftersale['item_list'] = $this->lib->getAppliedItems($aftersale['order_id'], $aftersaleId);
        $aftersale['img_list'] = attachment()->gallery(
            'aftersale',
            $aftersale['id'],
            'gallery',
            true
        );

        // 协商时间线 + 寄回物流 + 待确认网关退款
        $aftersale['timeline'] = $this->buildTimeline($aftersaleId);
        $aftersale['return_info'] = $this->buildReturnInfo($aftersaleId);
        $aftersale['pending_refunds'] = $this->buildPendingRefunds($aftersaleId, $aftersaleCtx);

        // 状态机可用动作（按当前态 + 类型）
        $aftersale['can_approve'] = ($statusRaw === AftersaleStatus::PENDING);
        $aftersale['can_reject'] = in_array($statusRaw, array(
            AftersaleStatus::PENDING,
            AftersaleStatus::RETURN_SHIPPED,
            AftersaleStatus::RECEIVED,
            AftersaleStatus::REFUND_FAILED,
        ), true) && (!$aftersale['whole_order'] || $refundedAmount <= 0);
        $aftersale['can_receive'] = ($statusRaw === AftersaleStatus::RETURN_SHIPPED);
        $aftersale['can_dispatch'] = in_array($statusRaw, array(
            AftersaleStatus::APPROVED,
            AftersaleStatus::RECEIVED,
            AftersaleStatus::REFUND_FAILED,
        ), true);
        $aftersale['has_pending_refunds'] = !empty($aftersale['pending_refunds']);
        $aftersale['can_dispatch'] = $aftersale['can_dispatch'] && !$aftersale['has_pending_refunds'];

        return array(
            'aftersale' => $aftersale,
            'unlock' => $unlock,
        );
    }

    /**
     * 组装售后协商时间线（dou_aftersale_log，倒序）。
     *
     * @param int $aftersaleId
     * @return array 每项 from/to 状态文案、动作、操作者、备注、时间
     */
    private function buildTimeline($aftersaleId)
    {
        $logs = DB::table('aftersale_log')
            ->where('aftersale_id', (int) $aftersaleId)
            ->order('id DESC')
            ->select();

        $operatorLabels = array(
            'user' => '买家',
            'admin' => '管理员',
            'work' => '工作人员',
            'system' => '系统',
            'webhook' => '网关回调',
        );

        $timeline = array();
        foreach ((array) $logs as $log) {
            $fromFmt = language()->dataLangFormat('aftersale_status_', (string) $log['from_status']);
            $toFmt = language()->dataLangFormat('aftersale_status_', (string) $log['to_status']);
            $operatorType = (string) $log['operator_type'];
            $timeline[] = array(
                'from' => Arr::get($fromFmt, 'format', (string) $log['from_status']),
                'to' => Arr::get($toFmt, 'format', (string) $log['to_status']),
                'action' => (string) $log['action'],
                'operator' => isset($operatorLabels[$operatorType]) ? $operatorLabels[$operatorType] : $operatorType,
                'note' => (string) $log['note'],
                'created_at' => ($logTs = Util::toTimestamp($log['created_at'])) !== null ? date('Y-m-d H:i:s', $logTs) : '',
            );
        }
        return $timeline;
    }

    /**
     * 取最新一条买家寄回物流（dou_aftersale_return）。
     *
     * @param int $aftersaleId
     * @return array|null
     */
    private function buildReturnInfo($aftersaleId)
    {
        $return = DB::table('aftersale_return')
            ->where('aftersale_id', (int) $aftersaleId)
            ->order('id DESC')
            ->find();
        if (!$return) {
            return null;
        }
        $shippedTs = Util::toTimestamp($return['shipped_at']);
        $return['shipped_at_format'] = $shippedTs !== null ? date('Y-m-d H:i', $shippedTs) : '';
        return $return;
    }

    /**
     * 取该售后单待确认的网关退款。
     *
     * @param int $aftersaleId 售后单 ID
     * @param array $currencyContext 售后币种快照
     * @return array
     */
    private function buildPendingRefunds($aftersaleId, array $currencyContext)
    {
        $rows = DB::table('order_refund')
            ->where('aftersale_id', (int) $aftersaleId)
            ->where('status', 'pending')
            ->order('id DESC')
            ->select();

        $list = array();
        foreach ((array) $rows as $row) {
            $list[] = array(
                'refund_sn' => (string) $row['refund_sn'],
                'channel' => (string) $row['channel'],
                'amount' => Util::formatCurrency((float) $row['amount'], $currencyContext),
                'created_at' => ($createdAtTs = Util::toTimestamp($row['created_at'])) !== null ? date('Y-m-d H:i', $createdAtTs) : '',
            );
        }
        return $list;
    }

    /**
     * 详情页 URL。
     *
     * @param int $aftersaleId
     * @return string
     */
    private function showUrl($aftersaleId)
    {
        return route('admin.aftersale.show', array('id' => (int) $aftersaleId));
    }

    /**
     * 审核同意（route=aftersale/approve）：PENDING → APPROVED，登记审核退款金额。
     *
     * 退货退款类型同意后进入 WAITING_RETURN（等买家寄回）；仅退款类型留在 APPROVED，
     * 由管理员点「派发退款」进入退款流程。
     *
     * @param int $aftersaleId
     * @param float $approvedAmount 审核通过的退款金额
     * @param string $note 审核备注（写入协商时间线）
     * @param int $adminId
     * @param string $ip
     * @return void
     * @throws DomainException
     */
    public function approve($aftersaleId, $approvedAmount, $note, $adminId, $ip)
    {
        $error = $this->dispatcher->approve($aftersaleId, $approvedAmount, $note, 'admin', (int) $adminId, (string) $ip);
        if ($error !== '') {
            throw new DomainException(lang($error), $this->showUrl($aftersaleId));
        }

        throw new RedirectException($this->showUrl($aftersaleId));
    }

    /**
     * 驳回售后（route=aftersale/reject）：PENDING/RETURN_SHIPPED/RECEIVED/REFUND_FAILED → REJECTED。
     *
     * 退款失败（REFUND_FAILED）时驳回表示「关闭售后且不再退款」：
     * 先释放待确认网关退款占用，再把订单从退款中恢复到退款前状态。
     *
     * @param int $aftersaleId
     * @param string $note 驳回理由
     * @param int $adminId
     * @param string $ip
     * @return void
     * @throws DomainException
     */
    public function reject($aftersaleId, $note, $adminId, $ip)
    {
        if (!$this->dispatcher->reject($aftersaleId, $note, 'admin', (int) $adminId, (string) $ip)) {
            throw new DomainException(lang('aftersale_handle_wrong'), $this->showUrl($aftersaleId));
        }

        throw new RedirectException($this->showUrl($aftersaleId));
    }

    /**
     * 确认收货（route=aftersale/receive）：RETURN_SHIPPED → RECEIVED。
     *
     * @param int $aftersaleId
     * @param int $adminId
     * @param string $ip
     * @return void
     * @throws DomainException
     */
    public function receive($aftersaleId, $adminId, $ip)
    {
        if (!$this->dispatcher->receive($aftersaleId, 'admin', (int) $adminId, (string) $ip)) {
            throw new DomainException(lang('aftersale_handle_wrong'), $this->showUrl($aftersaleId));
        }

        throw new RedirectException($this->showUrl($aftersaleId));
    }

    /**
     * 派发退款（route=aftersale/dispatch_refund）：APPROVED/RECEIVED/REFUND_FAILED → REFUNDING → 自动退钱包腿。
     *
     * 钱包腿同步到账；网关腿落 pending，待管理员在网关后台完成后点「确认网关退款」收尾。
     *
     * @param int $aftersaleId
     * @param int $adminId
     * @param string $ip
     * @return void
     * @throws DomainException
     */
    public function dispatchRefund($aftersaleId, $adminId, $ip)
    {
        $aftersaleId = (int) $aftersaleId;
        $aftersale = DB::table('aftersale')->where('id', $aftersaleId)->find();
        if (!$aftersale) {
            throw new DomainException(lang('item_not_exist'), route('admin.aftersale'));
        }
        $allowed = array(AftersaleStatus::APPROVED, AftersaleStatus::RECEIVED, AftersaleStatus::REFUND_FAILED);
        if (!in_array((string) $aftersale['status'], $allowed, true)) {
            throw new DomainException(lang('aftersale_handle_wrong'), '');
        }
        $order = DB::table('order')->where('id', (int) $aftersale['order_id'])->find();
        if (!$order || !OrderPolicy::isRefundable($order['module'])) {
            throw new DomainException(lang('order_aftersale_not_supported'), '');
        }
        // 积分兑换订单不允许退款
        if (isset($order['mode']) && (string) $order['mode'] === 'point') {
            throw new DomainException(lang('order_aftersale_not_supported'), '');
        }

        if (!$this->dispatcher->dispatch($aftersaleId, 'admin', (int) $adminId, (string) $ip)) {
            throw new DomainException(lang('aftersale_handle_wrong'), '');
        }

        throw new RedirectException($this->showUrl($aftersaleId));
    }

    /**
     * 确认网关退款已完成（route=aftersale/confirm_gateway_refund）。
     *
     * @param string $refundSn 待确认的退款单号
     * @param int $adminId
     * @param string $ip
     * @return void
     * @throws DomainException
     */
    public function confirmGatewayRefund($refundSn, $adminId, $ip)
    {
        $refundSn = (string) $refundSn;
        $refund = DB::table('order_refund')->where('refund_sn', $refundSn)->find();
        if (!$refund) {
            throw new DomainException(lang('item_not_exist'), route('admin.aftersale'));
        }
        $aftersaleId = (int) $refund['aftersale_id'];

        if (!$this->dispatcher->confirmGatewayRefund($refundSn, 'admin', (int) $adminId, (string) $ip)) {
            throw new DomainException(lang('aftersale_handle_wrong'), $aftersaleId > 0 ? $this->showUrl($aftersaleId) : route('admin.aftersale'));
        }

        if ($aftersaleId > 0) {
            throw new RedirectException($this->showUrl($aftersaleId));
        }
        throw new RedirectException(route('admin.aftersale'));
    }

    /**
     * 标记网关退款失败（route=aftersale/fail_gateway_refund）。
     *
     * 超时转 REFUND_FAILED 后，管理员在网关后台确认未退款时使用；
     * 释放 pending 占用并把 REFUNDING 收敛为 REFUND_FAILED，之后可重新派发退款。
     *
     * @param int $aftersaleId
     * @param int $adminId
     * @param string $ip
     * @return void
     * @throws DomainException
     */
    public function failGatewayRefund($aftersaleId, $adminId, $ip)
    {
        if (!$this->dispatcher->failGatewayRefund($aftersaleId, 'admin', (int) $adminId, (string) $ip)) {
            throw new DomainException(lang('aftersale_handle_wrong'), $this->showUrl($aftersaleId));
        }

        throw new RedirectException($this->showUrl($aftersaleId));
    }
}
