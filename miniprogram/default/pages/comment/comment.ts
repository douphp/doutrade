// pages/comment/comment.ts
// 发表评论表单页：与 comment.wxml 配对（数据来自 comment.user.add，提交走 comment.user.store）
import { createStoreBindings } from '../../libs/mobx-miniprogram-bindings/index.js'
import { authStore, commonStore } from '../../stores/index.js'
import { http } from '../../services/http.js'
import { filebox, fileDel } from '../../services/upload.js'
import { route } from '../../utils/route.js'
import { douMsg } from '../../utils/ui.js'
import { pageTitle } from '../../utils/page_title.js'

Page({
  data: {
    avatarTemp: '',
    checkValue: 1,
    textAreaMaxLen: 300,
    inputValueLength: 0,
    anonymous: 0,
    content: '',
    stars: [0, 1, 2, 3, 4],
    normalSrc: '../../images/star.png',
    selectedSrc: '../../images/star_on.png',
    star_unit: 5,
  } as Record<string, any>,

  onShow() {
    authStore.ensureLogin()
  },

  onLoad(options) {
    const that = this

    that.setData({ title: pageTitle('comment') })

    this.storeBindings = createStoreBindings(this, {
      store: commonStore,
      fields: ['site', 'lang', 'data', 'param', 'features'],
    })

    authStore.ensureLogin().then(function (ok) {
      if (!ok) return
      http
        .get(route('comment.user.add'), {
          order_item_id: options.order_item_id,
        })
        .then(function (data) {
          that.setData({
            item: data.item,
            order_item_id: data.order_item_id,
            img_list: data.html_file_list || [],
            galleryReady: true,
          })
        })
        .catch(function (err) {
          douMsg(err.message || 'request_failed')
        })
    })
  },

  onUnload() {
    if (this.storeBindings) {
      this.storeBindings.destroyStoreBindings()
    }
  },

  commentPost(e: WechatMiniprogram.CustomEvent) {
    if (!this.data.galleryReady || this.data.galleryBusy || this.data.gallerySubmitting) return
    const that = this

    that.setData({ gallerySubmitting: true })
    authStore.ensureLogin().then(function (ok) {
      if (!ok) {
        that.setData({ gallerySubmitting: false })
        return
      }
      return http
        .post(route('comment.user.store'), {
          order_item_id: e.detail.value.order_item_id,
          content: e.detail.value.content,
          star: e.detail.value.star,
          anonymous: e.detail.value.anonymous,
        })
        .then(function (data) {
          douMsg(data.success || 'ok', '/pages/comment/user')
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

  bindKeyInput(e: WechatMiniprogram.CustomEvent) {
    const maxLen = this.data.textAreaMaxLen
    if (e.detail.value.length > maxLen) {
      this.setData({ inputValueLength: maxLen, inputValue: e.detail.value })
    } else {
      this.setData({ inputValueLength: e.detail.value.length, inputValue: e.detail.value })
    }
  },

  selectServer(e: WechatMiniprogram.TouchEvent) {
    // 星级最低 1 分（后端也会把越界值收敛为默认 5 分）
    this.setData({ star_unit: e.currentTarget.dataset.star_unit })
  },

  anonymous(e: WechatMiniprogram.CustomEvent) {
    if (e.detail.value.includes('1')) {
      this.setData({ anonymous: 1 })
    } else {
      this.setData({ anonymous: 0 })
    }
  },

  douNavigateTo(e: WechatMiniprogram.TouchEvent) {
    const url = e.currentTarget.dataset.url
    if (!url) {
      return
    }
    wx.navigateTo({ url })
  },
})
