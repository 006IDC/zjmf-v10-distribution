(function () {
  'use strict';

  const adminPath = window.location.pathname.split('/')[1];
  const endpoint = '/' + adminPath + '/addon';
  const params = (action) => ({_plugin: 'six_distribution', _controller: 'center', _action: action});

  function result(response) {
    const payload = response.data;
    if (!payload || Number(payload.status) !== 200) {
      throw new Error(payload && payload.msg ? payload.msg : '请求失败，请刷新重试。');
    }
    return payload.data;
  }

  function newRequestKey() {
    const bytes = window.crypto.getRandomValues(new Uint8Array(16));
    return Array.from(bytes, (value) => value.toString(16).padStart(2, '0')).join('');
  }

  new Vue({
    el: '#six-distribution-basic',
    data: {
      busy: false,
      data: null,
      error: '',
      message: '',
      employee: 0,
      reviewState: 'pending',
      reviewPage: 1,
      closedPage: 1,
      states: {pending: '待审核', approved: '待打款', rejected: '已拒绝', paid: '已打款'},
      orders: {
        order_lines: '订单项与订单金额待核对',
        order_changed: '订单金额或状态待核对',
        refund_scope: '退款范围待核对',
        refund_pending: '原生退款处理中',
        refund_total: '退款合计待核对',
        host_refund: '产品周期退款待核对'
      },
      staff: {form: 'staff', staff_id: '', enabled: '1'},
      owner: {form: 'owner', client_id: '', staff_id: ''},
      rate: {form: 'rate', product_id: '', percentage: ''},
      withdrawal: {amount: '', account: '', request_key: ''},
      withdrawalStaffId: 0,
      decision: {id: '', state: 'approved', reference: ''},
      refundReview: {form: 'refund', order_id: '', commission: '', reference: ''},
      recovery: {form: 'recovery', order_id: '', staff_id: '', rates: '', reference: ''}
    },
    computed: {
      invite() {
        return window.location.origin + this.data.personal.invite;
      }
    },
    mounted() {
      this.load();
    },
    methods: {
      money(value) {
        const cents = BigInt(value || 0);
        const absolute = cents < 0n ? -cents : cents;
        return (cents < 0n ? '-' : '') + absolute / 100n + '.' + String(absolute % 100n).padStart(2, '0');
      },
      async read() {
        this.data = result(await Axios.get(endpoint, {baseURL: '', params: {
          ...params('overview'), employee: this.employee,
          review_state: this.reviewState, review_page: this.reviewPage, closed_page: this.closedPage
        }}));
        if (this.data.review) this.reviewPage = this.data.review.page;
        if (this.data.review) this.closedPage = this.data.review.closed_page;
        const staffId = this.data.personal ? Number(this.data.personal.staff_id) : 0;
        if (staffId !== this.withdrawalStaffId) {
          this.withdrawal = {amount: '', account: '', request_key: ''};
          this.withdrawalStaffId = staffId;
        }
        if (staffId && !this.withdrawal.request_key) {
          try {
            this.withdrawal.request_key = window.sessionStorage.getItem('six-distribution-withdraw:' + staffId) || '';
          } catch (_) {}
        }
      },
      selectReviewState() {
        this.reviewPage = 1;
        this.load();
      },
      reviewTurn(page) {
        if (this.busy || !this.data || !this.data.review || page < 1 || page > this.data.review.pages) return;
        this.reviewPage = page;
        this.load();
      },
      closedTurn(page) {
        if (this.busy || !this.data || !this.data.review || page < 1 || page > this.data.review.closed_pages) return;
        this.closedPage = page;
        this.load();
      },
      checkEmployee(id) {
        this.employee = id;
        this.load();
      },
      async load() {
        if (this.busy) return;
        this.busy = true;
        this.error = '';
        this.message = '';
        try {
          await this.read();
        } catch (e) {
          this.data = null;
          this.error = e.message;
        } finally {
          this.busy = false;
        }
      },
      async mutate(action, form, message, afterSave) {
        if (this.busy) return;
        this.busy = true;
        this.error = '';
        this.message = '';
        try {
          result(await Axios.post(endpoint, form, {baseURL: '', params: params(action)}));
          this.message = message;
          if (afterSave) afterSave();
          await this.read();
        } catch (e) {
          this.error = e.message;
          if (this.message) this.data = null;
        } finally {
          this.busy = false;
        }
      },
      async sendWithdrawal() {
        if (this.busy || !this.data || !this.data.personal) return;
        const slot = 'six-distribution-withdraw:' + this.data.personal.staff_id;
        if (!this.withdrawal.request_key) this.withdrawal.request_key = newRequestKey();
        const form = {...this.withdrawal};
        try { window.sessionStorage.setItem(slot, form.request_key); } catch (_) {}
        this.busy = true;
        this.error = '';
        this.message = '';
        try {
          let payload;
          try { payload = (await Axios.post(endpoint, form, {baseURL: '', params: params('withdraw')})).data; }
          catch (error) {
            payload = (error.response && error.response.data) || error.data;
          }
          if (payload && Number(payload.status) === 400 && payload.data?.application_closed === true) {
            this.withdrawal = {amount: '', account: '', request_key: ''};
            try { window.sessionStorage.removeItem(slot); } catch (_) {}
            this.error = payload.msg || '原申请已结束，请核对提现记录。';
            return;
          }
          if (!payload || Number(payload.status) !== 200 || !payload.data || !(Number(payload.data.id) > 0)) {
            this.error = (payload && payload.msg ? payload.msg + ' ' : '') + '提现结果暂未确认，请核对记录，并按原金额和收款档案编号重试。';
            return;
          }
          try { window.sessionStorage.removeItem(slot); } catch (_) {}
          this.withdrawal = {amount: '', account: '', request_key: ''};
          this.message = '提现申请已提交。';
          try { await this.read(); }
          catch (_) {
            this.data = null;
            this.message = '提现申请已提交，记录刷新未完成，请刷新页面查看。';
          }
        } finally {
          this.busy = false;
        }
      }
    }
  });
}());
