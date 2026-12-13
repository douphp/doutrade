// pages/user/password_reset.ts
import { createStoreBindings } from '../../libs/mobx-miniprogram-bindings/index.js'
import { cartStore, commonStore } from '../../stores/index.js'
import { http } from '../../services/http.js'
import { route } from '../../utils/route.js'
import { douMsg } from '../../utils/ui.js'

Page({
  data: { channel: 'email', challenge: '', mobile: '', sending: false } as Record<string, any>,

  onLoad() {
    const that = this

    this.storeBindings = createStoreBindings(this, {
      store: commonStore,
      fields: ['site', 'lang', 'data', 'param', 'features'],
    })

    http
      .get(route('user.password_reset'))
      .then(function (data) {
        that.setData({ title: data.title })
      })
      .catch(function (err) {
        douMsg(err.message || 'request_failed')
      })
  },

  onShow() {
    cartStore.refresh()
  },

  onUnload() {
    if (this.storeBindings) {
      this.storeBindings.destroyStoreBindings()
    }
  },

  chooseChannel(e: WechatMiniprogram.CustomEvent) {
    this.setData({ channel: e.currentTarget.dataset.channel, challenge: '', mobile: '' })
  },

  passwordReset(e: WechatMiniprogram.CustomEvent) {
    if (this.data.sending) return
    const form = e.detail.value
    const isSms = this.data.channel === 'sms'
    const challenge = this.data.challenge
    const mobile = challenge ? this.data.mobile : (form.mobile || '').trim()
    const payload = isSms
      ? challenge
        ? {
          act: 'sms_reset',
          mobile,
          challenge,
          verification: form.verification,
          password: form.password,
          password_confirm: form.password_confirm,
        }
        : { act: 'sms_send', mobile }
      : { email: (form.email || '').trim() }

    this.setData({ sending: true })
    http
      .post(route('user.password_reset_post'), payload)
      .then((data) => {
        this.setData({ sending: false })
        if (data.__message) douMsg(data.__message)
        if (isSms && !challenge) {
          this.setData({ challenge: data.challenge, mobile })
        } else if (isSms) {
          setTimeout(() => wx.redirectTo({ url: '/pages/user/login_account' }), 1200)
        }
      })
      .catch((err) => {
        this.setData({ sending: false })
        douMsg(err.message || 'request_failed')
      })
  },

  resetChallenge() {
    this.setData({ challenge: '' })
  },
})
