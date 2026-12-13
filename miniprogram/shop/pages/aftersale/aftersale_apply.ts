// pages/aftersale/aftersale_apply.ts
import { createStoreBindings } from '../../libs/mobx-miniprogram-bindings/index.js'
import { authStore, commonStore } from '../../stores/index.js'
import { http } from '../../services/http.js'
import { filebox, fileDel } from '../../services/upload.js'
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

    that.setData({ title: pageTitle('aftersale') })

    this.storeBindings = createStoreBindings(this, {
      store: commonStore,
      fields: ['site', 'lang', 'data', 'param', 'features'],
    })

    authStore.ensureLogin().then(function (ok) {
      if (!ok) return
      http
        .get(route('aftersale.user.apply'), {
          order_sn: options.order_sn,
        })
        .then(function (data) {
          that.setData({
            item_list: data.item_list,
            whole_order: data.whole_order,
            refund_amount_format: data.refund_amount_format,
            order: data.order,
            img_list: data.img_list || [],
            galleryReady: true,
            draft_token: data.draft_token || '',
          })
        })
        .catch(function (err) {
          douMsg(err.message || 'request_failed', '/pages/order/user')
        })
    })
  },

  onUnload() {

    if (this.storeBindings) {
      this.storeBindings.destroyStoreBindings()
    }
  },

  checkboxChange(e: WechatMiniprogram.CustomEvent) {
    this.setData({ item_list_data: e.detail.value })
  },

  aftersaleApply(e: WechatMiniprogram.CustomEvent) {
    if (!this.data.galleryReady || this.data.galleryBusy || this.data.gallerySubmitting) return
    const that = this

    that.setData({ gallerySubmitting: true })
    authStore.ensureLogin().then(function (ok) {
      if (!ok) {
        that.setData({ gallerySubmitting: false })
        return
      }
      return http
        .post(route('aftersale.user.apply_post'), {
          order_sn: e.detail.value.order_sn,
          type: that.data.whole_order ? 'cancel_order' : e.detail.value.type || 'refund_only',
          reason: e.detail.value.reason,
          item_list: e.detail.value.item_list,
          draft_token: e.detail.value.draft_token || that.data.draft_token || '',
        })
        .then(function () {
          wx.navigateTo({ url: '/pages/aftersale/aftersale' })
        })
    }).catch(function (err) {
      that.setData({ gallerySubmitting: false })
      douMsg(err.message || 'request_failed')
    })
  },

  filebox(e: WechatMiniprogram.TouchEvent) {
    return filebox(this, e)
  },

  fileDel(e: WechatMiniprogram.TouchEvent) {
    return fileDel(this, e)
  },

  douNavigateTo(e: WechatMiniprogram.TouchEvent) {
    wx.navigateTo({ url: e.currentTarget.dataset.url })
  },
})
