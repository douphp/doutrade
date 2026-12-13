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

namespace Dou\Front\Service\Aftersale;

use Dou\Core\Domain\Aftersale\AftersaleStatus;
use Dou\Core\Domain\Aftersale\AftersaleType;
use Dou\Core\Domain\Order\OrderStatus;
use Dou\Core\Facade\DB;
use Dou\Core\Infra\Log\Log;
use Dou\Core\Service\Aftersale\AftersaleItemQuery;
use Dou\Core\Service\Aftersale\AftersaleRefundDispatcher;
use Dou\Core\Service\Aftersale\AftersaleService as AftersaleCore;
use Dou\Core\Service\Aftersale\AftersaleStatusTransition;
use Dou\Core\Service\BaseService;
use Dou\Core\Support\Util;
use Dou\Front\Model\Aftersale\Aftersale;
use Dou\Front\Service\File\FileService;

if (!defined('IN_DOUCO')) {
    die('Hacking attempt');
}

/**
 * 前台售后服务业务层（买家申请 + 工作台处理）
 */
class AftersaleService extends BaseService
{
    /** @var AftersaleCore */
    private $lib;

    /** @var AftersaleStatusTransition */
    private $transition;

    /** @var AftersaleItemQuery */
    private $itemQuery;

    /** @var AftersaleRefundDispatcher */
    private $refundDispatcher;

    /**
     * @param AftersaleCore $lib
     * @param AftersaleStatusTransition $transition 售后状态机
     * @param AftersaleItemQuery $itemQuery 按行可申请余量查询
     * @param AftersaleRefundDispatcher $refundDispatcher 统一退款派发
     */
    public function __construct(AftersaleCore $lib, AftersaleStatusTransition $transition, AftersaleItemQuery $itemQuery, AftersaleRefundDispatcher $refundDispatcher)
    {
        $this->lib = $lib;
        $this->transition = $transition;
        $this->itemQuery = $itemQuery;
        $this->refundDispatcher = $refundDispatcher;
    }

    /**
     * 会员售后列表（已格式化，含订单快照）
     *
     * @param int $userId
     * @param int $page
     * @param string $pageUrl 分页基础 URL
     * @return array ['list' => array, 'pager' => string]
     */
    public function buildAftersaleUserListData($userId, $page, $pageUrl)
    {
        $pagerUrl = $pageUrl ?: null;
        $result = Aftersale::filterByUserId($userId)
            ->applyDefaultOrder()
            ->paginate(15, $page, $pagerUrl);

        $aftersaleList = array();
        foreach ($result['list'] as $model) {
            $row = $model->toArray();
            $order = DB::table('order')
                ->field('order_sn, order_amount, shipped_at')
                ->where('id', intval($row['order_id']))
                ->find();

            $order['url'] = route('order.user.show', ['order_sn' => $order['order_sn']]);
            $order['shipped_at'] = date('Y-m-d', strtotime($order['shipped_at']));

            $aftersaleId = (int) $row['id'];
            $aftersaleCtx = currency()->contextForAftersale($row);
            $aftersaleList[] = array(
                'id' => $row['id'],
                'aftersale_sn' => $row['aftersale_sn'],
                'detail_url' => route('aftersale.user.show', array('id' => $aftersaleId)),
                'order' => $order,
                'aftersale_money' => Util::formatCurrency($row['refunded_amount'], $aftersaleCtx),
                'item_list' => $this->lib->getAppliedItems($row['order_id'], $aftersaleId),
                'img_list' => attachment()->gallery('aftersale', $row['id'], 'gallery', true),
                'reason' => $row['reason'],
                'handle_record' => $this->lib->getHandleRecordByAftersaleId($aftersaleId),
                'status' => language()->dataLangFormat('aftersale_status_', $row['status']),
                'is_handle' => ((string) $row['status'] !== AftersaleStatus::PENDING),
                'created_at' => date('Y-m-d H:i', strtotime($row['created_at'])),
            );
        }

        return array('list' => $aftersaleList, 'pager' => $result['pager']);
    }

    /**
     * 获取申请售后所需数据（含订单信息与商品清单）
     *
     * @param string $orderSn
     * @param int $userId
     * @return array ['order' => array|null, 'item_list' => array, 'img_list' => mixed, 'can_apply' => bool]
     */
    public function buildAftersaleApplyData($orderSn, $userId)
    {
        $order = DB::table('order')
            ->where('order_sn', $orderSn)
            ->where('user_id', intval($userId))
            ->find();

        if (!$order) {
            return array('order' => null, 'item_list' => array(), 'img_list' => array(), 'can_apply' => false);
        }
        $order['order_id'] = (int) $order['id'];

        $canApply = (bool) $this->lib->ifCanAftersale($order['order_id'], $userId);
        $wholeOrder = $this->lib->requiresWholeOrderCancellation($order);
        $refundAmount = $wholeOrder ? currency()->orderAmount($order) : 0.0;
        if ($wholeOrder && $refundAmount > $this->refundDispatcher->availableRefundAmount($order['order_id']) + 0.005) {
            $canApply = false;
        }

        // 申请页只展示仍有可退余量且有可退金额的行，避免已退完商品被重复勾选后静默失效。
        $refundable = $this->itemQuery->refundableItems($order['order_id']);
        $orderItemIds = array();
        $quantityMap = array();
        foreach ($refundable as $orderItemId => $line) {
            if (($wholeOrder && (int) $line['quantity_total'] > 0)
                || ((int) $line['quantity_left'] > 0 && (float) $line['amount_left'] > 0)) {
                $orderItemIds[] = (int) $orderItemId;
                $quantityMap[(int) $orderItemId] = (int) $line[$wholeOrder ? 'quantity_total' : 'quantity_left'];
            }
        }
        $itemList = empty($orderItemIds)
            ? array()
            : $this->lib->getAftersaleItemList($order['order_id'], array(), false, $orderItemIds, $quantityMap);

        return array(
            'order' => $order,
            'item_list' => $itemList,
            'img_list' => array(),
            'can_apply' => $canApply && !empty($itemList),
            'whole_order' => $wholeOrder,
            'refund_amount_format' => $wholeOrder ? Util::formatCurrency($refundAmount, currency()->contextForOrder($order)) : '',
        );
    }

    /**
     * 提交售后申请（写库）
     *
     * @param string $orderSn
     * @param int $userId
     * @param string $reason
     * @param array $submittedItems 退货时选择的 order_item.id 列表
     * @param string $type 申请页提交的售后类型，由订单当前履约状态复核
     * @param string $draftToken 上传草稿令牌，提交后把草稿附件 claim 到真实 aftersale_id
     * @return array ['success' => bool, 'error' => string] error 为空表示成功
     */
    public function submitAftersaleApply($orderSn, $userId, $reason, array $submittedItems, $type = AftersaleType::REFUND_ONLY, $draftToken = '')
    {
        $aftersaleSn = $this->lib->createAftersaleSn();
        DB::beginTransaction();
        try {
            // 与发货共用订单行锁，避免申请期间订单越过发货边界。
            $order = DB::table('order')->where('order_sn', $orderSn)->where('user_id', (int) $userId)->lock('FOR UPDATE')->find();
            if (!$order || !$this->lib->ifCanAftersale((int) $order['id'], (int) $userId)) {
                DB::rollback();
                return array('success' => false, 'error' => 'order_wrong');
            }

            $wholeOrder = $this->lib->requiresWholeOrderCancellation($order);
            $validTypes = $wholeOrder ? array(AftersaleType::CANCEL_ORDER) : array(AftersaleType::REFUND_ONLY, AftersaleType::REFUND_WITH_RETURN);
            if (!in_array($type, $validTypes, true)) {
                DB::rollback();
                return array('success' => false, 'error' => 'order_wrong');
            }
            $refundable = $this->itemQuery->refundableItems((int) $order['id']);
            $itemIds = $wholeOrder ? array_keys($refundable) : array_unique(array_map('intval', $submittedItems));
            if (empty($itemIds)) {
                DB::rollback();
                return array('success' => false, 'error' => 'items_required');
            }
            $items = array();
            $applyAmount = 0.0;
            foreach ($itemIds as $itemId) {
                $line = isset($refundable[$itemId]) ? $refundable[$itemId] : null;
                if (!$line || $line['quantity_left'] <= 0
                    || ($wholeOrder && $line['quantity_left'] !== $line['quantity_total'])
                    || (!$wholeOrder && $line['amount_left'] <= 0)) {
                    DB::rollback();
                    return array('success' => false, 'error' => 'invalid_items');
                }
                $items[] = $line;
                $applyAmount += $line['amount_left'];
            }
            $applyAmount = $wholeOrder ? currency()->orderAmount($order) : round($applyAmount, 2);
            if ($wholeOrder && $applyAmount > $this->refundDispatcher->availableRefundAmount((int) $order['id']) + 0.005) {
                DB::rollback();
                return array('success' => false, 'error' => 'order_wrong');
            }

            // 原子占位：只有 allow_aftersale=1 的订单才能被本次申请占用，防并发重复申请。
            $claimed = DB::table('order')
                ->where('id', intval($order['id']))
                ->where(function ($q) {
                    $q->where('allow_aftersale', '1')->whereOr('status', OrderStatus::PAID);
                })
                ->data(array(
                    'allow_aftersale' => 0,
                    'aftersale_status' => 1,
                ))
                ->update();
            if (!$claimed) {
                DB::rollback();
                return array('success' => false, 'error' => 'order_wrong');
            }

            $aftersale = Aftersale::create(array(
                'aftersale_sn' => $aftersaleSn,
                'order_id' => $order['id'],
                'user_id' => $userId,
                'type' => $type,
                'currency_code' => isset($order['currency_code']) ? (string) $order['currency_code'] : '',
                'currency_rate' => isset($order['currency_rate']) ? (float) $order['currency_rate'] : 1,
                'currency_decimal' => isset($order['currency_decimal']) ? (int) $order['currency_decimal'] : 2,
                'apply_amount' => $applyAmount,
                'reason' => $reason,
                'status' => AftersaleStatus::PENDING,
                'created_at' => date('Y-m-d H:i:s'),
            ));
            if (!$aftersale) {
                DB::rollback();
                return array('success' => false, 'error' => 'save_failed');
            }
            $aftersaleId = (int) $aftersale['id'];

            // 写明细行
            foreach ($items as $line) {
                if (!DB::table('aftersale_item')->data(array(
                        'aftersale_id' => $aftersaleId,
                        'order_id' => (int) $order['id'],
                        'order_item_id' => (int) $line['order_item_id'],
                        'item_id' => (int) $line['item_id'],
                        'quantity' => (int) $line['quantity_left'],
                        'amount' => $line['amount_left'],
                        'reason' => (string) $reason,
                    ))->insert()) {
                    throw new \Exception('aftersale item insert failed');
                }
            }

            // 申请时间线
            $this->transition->writeLog($aftersaleId, 'apply', 'user', $userId, (string) $reason);

            DB::commit();
        } catch (\Exception $e) {
            DB::rollback();
            return array('success' => false, 'error' => 'save_failed');
        }

        Log::orderEvent('aftersale_applied', array('order_id' => (int) $order['id'], 'order_sn' => $orderSn,
            'aftersale_id' => $aftersaleId, 'aftersale_sn' => $aftersaleSn, 'stage' => $type, 'operator_type' => 'user', 'operator_id' => (int) $userId));

        // 草稿附件提交后绑定到真实 aftersale_id，draft → owned；附件失败不回滚已创建的售后单。
        if ($draftToken !== '') {
            try {
                FileService::claimGalleryDrafts('aftersale', $draftToken, $aftersaleId, $userId);
            } catch (\Exception $e) {
                // 附件绑定失败不影响已创建的售后单，仅记录日志
                Log::warning('aftersale attachment claim failed: ' . $e->getMessage(), array('channel' => 'aftersale'));
            }
        }

        return array('success' => true, 'error' => '');
    }

    /**
     * 买家售后详情（含协商时间线、寄回物流、可执行动作）。
     *
     * @param int $aftersaleId
     * @param int $userId 当前登录会员（用于归属校验）
     * @return array|null 非本人或不存在返回 null
     */
    public function buildAftersaleShowData($aftersaleId, $userId)
    {
        $aftersaleId = (int) $aftersaleId;
        $aftersaleModel = Aftersale::find($aftersaleId);
        $aftersale = $aftersaleModel ? $aftersaleModel->getAttributes() : null;
        if (!$aftersale || (int) $aftersale['user_id'] !== (int) $userId) {
            return null;
        }

        $aftersale['id'] = (int) $aftersale['id'];
        $statusRaw = (string) $aftersale['status'];
        $typeRaw = (string) $aftersale['type'];
        $aftersale['status_raw'] = $statusRaw;
        $aftersale['type_format'] = AftersaleType::isValid($typeRaw)
            ? lang('aftersale_type_' . $typeRaw)
            : lang('aftersale_type_refund_only');
        $aftersale['status'] = language()->dataLangFormat('aftersale_status_', $statusRaw);
        $aftersaleCtx = currency()->contextForAftersale($aftersale);
        $aftersale['currency_code'] = $aftersaleCtx['code'];
        $aftersale['apply_amount_format'] = Util::formatCurrency((float) $aftersale['apply_amount'], $aftersaleCtx);
        $aftersale['refunded_amount_format'] = (float) $aftersale['refunded_amount'] > 0
            ? Util::formatCurrency((float) $aftersale['refunded_amount'], $aftersaleCtx)
            : lang('none');
        $aftersale['created_at'] = date('Y-m-d H:i:s', strtotime($aftersale['created_at']));

        $order = DB::table('order')
            ->field('order_sn, order_amount, shipped_at')
            ->where('id', intval($aftersale['order_id']))
            ->find();
        if ($order) {
            $order['order_id'] = (int) $aftersale['order_id'];
            $order['url'] = route('order.user.show', array('order_sn' => $order['order_sn']));
            $order['shipped_at'] = $order['shipped_at'] ? date('Y-m-d', strtotime($order['shipped_at'])) : '';
        }
        $aftersale['order'] = $order;

        $aftersale['item_list'] = $this->lib->getAppliedItems($aftersale['order_id'], $aftersaleId);
        $aftersale['img_list'] = attachment()->gallery('aftersale', $aftersaleId, 'gallery', true);
        $aftersale['timeline'] = $this->buildTimeline($aftersaleId);

        $returnInfo = DB::table('aftersale_return')->where('aftersale_id', $aftersaleId)->order('id DESC')->find();
        if ($returnInfo) {
            $shippedTs = Util::toTimestamp($returnInfo['shipped_at']);
            $returnInfo['shipped_at_format'] = $shippedTs !== null ? date('Y-m-d H:i', $shippedTs) : '';
        }
        $aftersale['return_info'] = $returnInfo;

        $aftersale['can_return_ship'] = ($statusRaw === AftersaleStatus::WAITING_RETURN);
        $aftersale['can_cancel'] = in_array($statusRaw, array(
            AftersaleStatus::PENDING,
            AftersaleStatus::WAITING_RETURN,
        ), true);

        return $aftersale;
    }

    /**
     * 组装售后协商时间线（dou_aftersale_log，倒序）。
     *
     * @param int $aftersaleId
     * @return array
     */
    private function buildTimeline($aftersaleId)
    {
        $logs = DB::table('aftersale_log')
            ->where('aftersale_id', (int) $aftersaleId)
            ->order('id DESC')
            ->select();

        $operatorLabels = array(
            'user' => lang('aftersale_operator_user'),
            'admin' => lang('aftersale_operator_admin'),
            'work' => lang('aftersale_operator_work'),
            'system' => lang('aftersale_operator_system'),
            'webhook' => lang('aftersale_operator_webhook'),
        );

        $timeline = array();
        foreach ((array) $logs as $log) {
            $fromFmt = language()->dataLangFormat('aftersale_status_', (string) $log['from_status']);
            $toFmt = language()->dataLangFormat('aftersale_status_', (string) $log['to_status']);
            $operatorType = (string) $log['operator_type'];
            $timeline[] = array(
                'from' => $fromFmt['format'] !== '' ? $fromFmt['format'] : (string) $log['from_status'],
                'to' => $toFmt['format'] !== '' ? $toFmt['format'] : (string) $log['to_status'],
                'operator' => isset($operatorLabels[$operatorType]) ? $operatorLabels[$operatorType] : $operatorType,
                'note' => (string) $log['note'],
                'created_at' => ($logTs = Util::toTimestamp($log['created_at'])) !== null ? date('Y-m-d H:i:s', $logTs) : '',
            );
        }
        return $timeline;
    }

    /**
     * 买家填写寄回运单（WAITING_RETURN → RETURN_SHIPPED）。
     *
     * @param int $aftersaleId
     * @param int $userId
     * @param string $shippingCompany
     * @param string $trackingNo
     * @param string $ip
     * @return array ['success' => bool, 'error' => string]
     */
    public function submitReturnShipping($aftersaleId, $userId, $shippingCompany, $trackingNo, $ip = '')
    {
        $shippingCompany = trim((string) $shippingCompany);
        $trackingNo = trim((string) $trackingNo);
        if ($shippingCompany === '' || $trackingNo === '') {
            return array('success' => false, 'error' => lang('aftersale_return_required'));
        }

        $ok = $this->refundDispatcher->returnShipping($aftersaleId, $userId, $shippingCompany, $trackingNo, $ip);
        return array('success' => $ok, 'error' => $ok ? '' : lang('aftersale_handle_wrong'));
    }

    /**
     * 买家撤销售后（PENDING / WAITING_RETURN → CANCELLED）。
     *
     * @param int $aftersaleId
     * @param int $userId
     * @param string $ip
     * @return array ['success' => bool, 'error' => string]
     */
    public function cancelAftersale($aftersaleId, $userId, $ip = '')
    {
        $ok = $this->refundDispatcher->cancel($aftersaleId, 'user', $userId, $ip);
        return array('success' => $ok, 'error' => $ok ? '' : lang('aftersale_handle_wrong'));
    }

    /**
     * 工作人员售后列表（分页，可按状态筛选）
     *
     * @param string $status 'all' 或具体状态字符串
     * @param int $page
     * @param int $pageSize
     * @return array ['list' => array, 'pager' => mixed, 'status_list' => array]
     */
    public function buildAftersaleWorkListData($status, $page, $pageSize = 10)
    {
        $query = DB::table('aftersale');
        if ($status !== 'all') {
            $query->where('status', $status);
        }

        $result = $query->order('id DESC')->paginate($pageSize, $page);

        $aftersaleList = array();
        foreach ((array) $result['list'] as $row) {
            $order = DB::table('order')
                ->field('order_sn, order_amount, shipped_at')
                ->where('id', intval($row['order_id']))
                ->find();

            $aftersaleId = (int) $row['id'];
            $aftersaleCtx = currency()->contextForAftersale($row);
            $aftersaleList[] = array(
                'id' => $row['id'],
                'aftersale_sn' => $row['aftersale_sn'],
                'order' => $order,
                'aftersale_money' => Util::formatCurrency($row['refunded_amount'], $aftersaleCtx),
                'item_list' => $this->lib->getAppliedItems($row['order_id'], $aftersaleId),
                'reason' => $row['reason'],
                'handle_record' => $this->lib->getHandleRecordByAftersaleId($aftersaleId),
                'status' => language()->dataLangFormat('aftersale_status_', $row['status']),
                'is_handle' => ((string) $row['status'] !== AftersaleStatus::PENDING),
                'created_at' => date('Y-m-d H:i', strtotime($row['created_at'])),
            );
        }

        return array(
            'list' => $aftersaleList,
            'pager' => $result['pager'],
            'status_list' => language()->dataListLangFormat('aftersale_status_', 'all,' . implode(',', AftersaleStatus::all()), $status),
        );
    }

    /**
     * 工作人员售后单详情
     *
     * @param int $aftersaleId
     * @return array|null
     */
    public function buildAftersaleWorkShowData($aftersaleId)
    {
        $aftersaleModel = Aftersale::find(intval($aftersaleId));
        $aftersale = $aftersaleModel ? $aftersaleModel->getAttributes() : null;
        if (!$aftersale) {
            return null;
        }

        $aftersaleId = (int) $aftersale['id'];
        $aftersale['id'] = $aftersaleId;
        $refundedAmount = (float) $aftersale['refunded_amount'];
        $approvedAmount = (float) $aftersale['approved_amount'];
        $aftersaleCtx = currency()->contextForAftersale($aftersale);
        $aftersale['currency_code'] = $aftersaleCtx['code'];
        $aftersale['aftersale_money'] = $refundedAmount > 0
            ? $refundedAmount
            : ($approvedAmount > 0 ? $approvedAmount : (float) $aftersale['apply_amount']);
        $aftersale['aftersale_money_format'] = $refundedAmount > 0
            ? Util::formatCurrency($refundedAmount, $aftersaleCtx)
            : lang('none');
        $aftersale['handle_record'] = $this->lib->getHandleRecordByAftersaleId($aftersaleId);
        $status = (string) $aftersale['status'];
        $aftersale['whole_order'] = ((string) $aftersale['type'] === AftersaleType::CANCEL_ORDER);
        $aftersale['is_handle'] = ($status !== AftersaleStatus::PENDING);
        $aftersale['can_approve'] = ($status === AftersaleStatus::PENDING);
        $aftersale['can_reject'] = AftersaleStatus::canTransit($status, AftersaleStatus::REJECTED);
        $aftersale['can_receive'] = ($status === AftersaleStatus::RETURN_SHIPPED);
        $aftersale['can_dispatch'] = in_array($status, array(AftersaleStatus::APPROVED, AftersaleStatus::RECEIVED, AftersaleStatus::REFUND_FAILED), true);
        $aftersale['status'] = language()->dataLangFormat('aftersale_status_', $status);
        $aftersale['apply_amount_format'] = Util::formatCurrency((float) $aftersale['apply_amount'], $aftersaleCtx);
        $aftersale['created_at'] = date('Y-m-d H:i:s', strtotime($aftersale['created_at']));

        $order = DB::table('order')
            ->field('order_sn, order_amount, shipped_at')
            ->where('id', intval($aftersale['order_id']))
            ->find();
        if ($order) {
            $order['order_id'] = (int) $aftersale['order_id'];
            $order['shipped_at'] = date('Y-m-d', strtotime($order['shipped_at']));
        }
        $aftersale['order'] = $order;

        $user = DB::table('user')
            ->field('user_sn, email')
            ->where('id', intval($aftersale['user_id']))
            ->find();
        if ($user) {
            $user['user_id'] = (int) $aftersale['user_id'];
        }
        $aftersale['user'] = $user;

        $aftersale['item_list'] = $this->lib->getAppliedItems($aftersale['order_id'], $aftersaleId);
        $aftersale['return_info'] = DB::table('aftersale_return')->where('aftersale_id', $aftersaleId)->find();
        $aftersale['pending_refunds'] = array();
        $refundRows = DB::table('order_refund')->where('aftersale_id', $aftersaleId)->where('status', 'pending')->select();
        foreach ((array) $refundRows as $row) {
            $aftersale['pending_refunds'][] = array(
                'refund_sn' => (string) $row['refund_sn'],
                'channel' => (string) $row['channel'],
                'amount_format' => Util::formatCurrency((float) $row['amount'], $aftersaleCtx),
            );
        }
        $aftersale['can_dispatch'] = $aftersale['can_dispatch'] && empty($aftersale['pending_refunds']);
        $aftersale['img_list'] = attachment()->gallery(
            'aftersale',
            $aftersaleId,
            'gallery',
            true
        );

        return $aftersale;
    }

    /**
     * 工作人员按后台共用规则处理售后。
     *
     * @param int $aftersaleId 售后单 ID
     * @param string $action 操作
     * @param string $amount 审核金额
     * @param string $note 处理备注
     * @param string $refundSn 网关退款单号
     * @param int $operatorId 工作人员 ID
     * @param string $ip 操作 IP
     * @return string 错误语言键，成功时为空
     */
    public function handleAftersaleWorkOrder($aftersaleId, $action, $amount, $note, $refundSn, $operatorId, $ip)
    {
        switch ($action) {
            case 'approve':
                return $this->refundDispatcher->approve($aftersaleId, $amount, $note, 'work', $operatorId, $ip);
            case 'reject':
                $ok = $note !== '' && $this->refundDispatcher->reject($aftersaleId, $note, 'work', $operatorId, $ip);
                break;
            case 'receive':
                $ok = $this->refundDispatcher->receive($aftersaleId, 'work', $operatorId, $ip);
                break;
            case 'dispatch':
                $ok = $this->refundDispatcher->dispatch($aftersaleId, 'work', $operatorId, $ip);
                break;
            case 'confirm_refund':
                $refundId = (int) DB::table('order_refund')->where('refund_sn', $refundSn)->value('aftersale_id');
                $ok = $refundId > 0 && $refundId === (int) $aftersaleId
                    && $this->refundDispatcher->confirmGatewayRefund($refundSn, 'work', $operatorId, $ip);
                break;
            case 'fail_refund':
                $ok = $this->refundDispatcher->failGatewayRefund($aftersaleId, 'work', $operatorId, $ip);
                break;
            default:
                $ok = false;
        }

        return $ok ? '' : 'aftersale_handle_wrong';
    }
}
