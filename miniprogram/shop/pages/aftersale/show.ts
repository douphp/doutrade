// pages/aftersale/show.ts
import { createStoreBindings } from '../../libs/mobx-miniprogram-bindings/index.js'
import { authStore, commonStore } from '../../stores/index.js'
import { http } from '../../services/http.js'
import { route } from '../../utils/route.js'
import { douMsg } from '../../utils/ui.js'
import { pageTitle } from '../../utils/page_title.js'

Page({
  data: {} as Record<string, any>,

  onShow() {
    authStore.ensureLogin()
  },

  onLoad(options) {
    const that = this

    that.setData({ title: pageTitle('aftersale_show') })

    this.storeBindings = createStoreBindings(this, {
      store: commonStore,
      fields: ['site', 'lang', 'data', 'param', 'features'],
    })

    this.setData({ id: options.id, buyer: options.buyer === '1' })
    this.loadDetail()
  },

  onUnload() {

    if (this.storeBindings) {
      this.storeBindings.destroyStoreBindings()
    }
  },

  loadDetail() {
    const that = this
    authStore.ensureLogin().then(function (ok) {
      if (!ok) return
      const name = that.data.buyer ? 'aftersale.user.show' : 'aftersale.work.show'
      return http.get(route(name, { id: that.data.id })).then(function (data) {
        that.setData({ aftersale: data.aftersale })
      })
    }).catch(function (err) {
      douMsg(err.message || 'request_failed')
    })
  },

  noteInput(e: WechatMiniprogram.CustomEvent) {
    this.setData({ note: e.detail.value })
  },

  approve(e: WechatMiniprogram.CustomEvent) {
    this.submitAction('aftersale.work.handle', {
      action: 'approve',
      aftersale_money: e.detail.value.aftersale_money,
      handle_record: this.data.note || '',
    })
  },

  merchantAction(e: WechatMiniprogram.TouchEvent) {
    this.submitAction('aftersale.work.handle', {
      action: e.currentTarget.dataset.action,
      refund_sn: e.currentTarget.dataset.refundSn,
      handle_record: this.data.note || '',
    })
  },

  returnShip(e: WechatMiniprogram.CustomEvent) {
    this.submitAction('aftersale.user.return_ship', e.detail.value)
  },

  cancelApply() {
    const that = this
    wx.showModal({
      content: this.data.lang.aftersale_cancel_confirm,
      success(result) {
        if (result.confirm) that.submitAction('aftersale.user.cancel', {})
      },
    })
  },

  submitAction(name: string, payload: Record<string, any>) {
    if (this.data.submitting) return
    const that = this
    this.setData({ submitting: true })
    authStore.ensureLogin().then(function (ok) {
      if (!ok) return
      return http.post(route(name), { ...payload, id: that.data.id }).then(function () {
        that.loadDetail()
      })
    }).catch(function (err) {
      douMsg(err.message || 'request_failed')
    }).finally(function () {
      that.setData({ submitting: false })
    })
  },

  douNavigateTo(e: WechatMiniprogram.TouchEvent) {
    wx.navigateTo({ url: e.currentTarget.dataset.url })
  },
})
