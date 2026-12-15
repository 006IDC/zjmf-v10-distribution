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
    el: '#content', components:{comConfig,comPagination},
    data: {
      tab: 'personal', settingsPane: 'staff', lookupSeq: {staff:0,client:0,product:0,cycle:0},
      month: '',
      monthPage: 1,
      options: {staff: [], client: [], product: [], cycle: []},
      batch: {form: 'owners', client_ids: [], staff_id: '0'},
      confirmVisible: false,
      pendingAssignment: null,
      policy: {form: 'policy', product_id: '', first: '', repeat: '', renew: '', upgrade: '', confirm_days: '0'},
      cycle: {form: 'cycle', product_id: '', cycle_name: '', scene: 'first', percentage: '0', reward: '0', enabled: '1'},
      orderColumns: [
        {colKey: 'order_id', title: '订单编号'}, {colKey: 'client_id', title: '客户编号'},
        {colKey: 'paid_at', title: '付款时间'}, {colKey: 'kind', title: '订单类型'},
        {colKey: 'cents', title: '当前佣金'}, {colKey: 'issue', title: '核对状态'}
      ],
      requestColumns: [
        {colKey: 'id', title: '编号'}, {colKey: 'amount_cents', title: '金额'},
        {colKey: 'state', title: '状态'}, {colKey: 'reference', title: '打款凭证'}
      ],
      openColumns: [
        {colKey: 'id', title: '编号'}, {colKey: 'staff_id', title: '员工'},
        {colKey: 'amount_cents', title: '金额'}, {colKey: 'account', title: '收款档案编号'},
        {colKey: 'state', title: '状态'}
      ],
      closedColumns: [
        {colKey: 'id', title: '编号'}, {colKey: 'staff_id', title: '员工'},
        {colKey: 'amount_cents', title: '金额'}, {colKey: 'state', title: '状态'},
        {colKey: 'reference', title: '凭证'}
      ],
      busy: false,
      data: null,
      error: '',
      message: '',
      employee: 0,
      reviewState: 'pending',
      reviewPage: 1,
      closedPage: 1,
      states: {pending: '待审核', approved: '待打款', rejected: '已拒绝', paid: '已打款'},
      scenes: {first: '首购', repeat: '复购', renew: '续费', upgrade: '升级'},
      stacking: {discounted: false, other: false, referralAvailable: false},
      orders: {
        excluded_discount: '优惠订单，不计提成',
        excluded_referral: '已有推介归属，不计提成',
        order_lines: '订单项与订单金额待核对',
        confirming: '确认期内，暂不可提现',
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
      decision: {form: 'decision', id: '', state: 'approved', reference: ''},
      refundReview: {form: 'refund', order_id: '', commission: '', reference: ''},
      recovery: {form: 'recovery', order_id: '', staff_id: '', rates: '', reference: ''}
    },
    computed: {
      months() {
        const now = new Date();
        return Array.from({length: 24}, (_, offset) => {
          const d = new Date(now.getFullYear(), now.getMonth() - offset, 1);
          return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0');
        });
      },
      invite() {
        return window.location.origin + this.data.personal.invite;
      }
    },
    mounted() {
      this.load();
    },
    methods: {
      validate(form) {
        const value = (key) => String(form[key] == null ? '' : form[key]).trim();
        const positiveId = (key) => /^[1-9][0-9]*$/.test(value(key));
        const money = (key) => /^[0-9]{1,12}(?:\.[0-9]{1,2})?$/.test(value(key));
        let error = '';
        switch (form.form) {
          case 'staff':
            if (!positiveId('staff_id') || !['0', '1'].includes(value('enabled'))) error = '请填写有效的管理员编号和销售状态。';
            break;
          case 'owner':
            if (!positiveId('client_id') || !/^(?:0|[1-9][0-9]*)$/.test(value('staff_id'))) error = '请填写有效的客户编号和销售编号。';
            break;
          case 'owners':
            if (!Array.isArray(form.client_ids) || form.client_ids.length < 1 || form.client_ids.length > 100
                || new Set(form.client_ids).size !== form.client_ids.length
                || form.client_ids.some((id) => !/^[1-9][0-9]*$/.test(String(id)))
                || !/^(?:0|[1-9][0-9]*)$/.test(value('staff_id'))) {
              error = '请选 1 至 100 位不同客户和有效销售员工。';
            }
            break;
          case 'rate':
            if (!positiveId('product_id') || !/^[0-9]{1,3}(?:\.[0-9]{1,2})?$/.test(value('percentage')) || Number(value('percentage')) > 100) error = '请填写有效的商品编号和不超过 100% 的提成比例。';
            break;
          case 'policy': {
            const validPercent = (key) => /^[0-9]{1,3}(?:\.[0-9]{1,2})?$/.test(value(key)) && Number(value(key)) <= 100;
            if (!positiveId('product_id') || !['first', 'repeat', 'renew', 'upgrade'].every(validPercent)
                || !/^(?:0|[1-9][0-9]*)$/.test(value('confirm_days')) || Number(value('confirm_days')) > 365) {
              error = '请选择商品，填写四类提成比例和 0 至 365 天确认期。';
            }
            break;
          }
          case 'cycle':
            if (!positiveId('product_id') || !value('cycle_name') || value('cycle_name').length > 120
                || !['first', 'repeat', 'renew', 'upgrade'].includes(value('scene'))
                || !/^[0-9]{1,3}(?:\.[0-9]{1,2})?$/.test(value('percentage'))
                || Number(value('percentage')) > 100 || !money('reward')
                || Number(value('reward')) > 10000 || !['0', '1'].includes(value('enabled'))) {
              error = '请选择商品和计费周期，填写有效的比例、奖励与启用状态。';
            }
            break;
          case 'recovery':
            if (!positiveId('order_id') || !positiveId('staff_id') || !value('rates') || value('rates').length > 500 || value('reference').length < 10 || value('reference').length > 200) error = '请填写原订单、销售、付款时比例及至少 10 字的原始凭据。';
            break;
          case 'refund':
            if (!positiveId('order_id') || !money('commission') || value('reference').length < 10 || value('reference').length > 200) error = '请填写原订单、退款后提成及至少 10 字的核对依据。';
            break;
          case 'decision':
            if (!positiveId('id') || !['approved', 'rejected', 'paid'].includes(value('state')) || (value('state') === 'paid' && (!value('reference') || value('reference').length > 120))) error = '请填写申请编号、审核操作和打款凭证。';
            break;
          case 'withdraw':
            if (!money('amount') || Number(value('amount')) <= 0 || !/^[A-Za-z0-9_-]{1,64}$/.test(value('account'))) error = '请填写有效的提现金额和线下收款档案编号。';
            break;
        }
        if (error) this.message = '';
        this.error = error;
        return !error;
      },
      money(value) {
        const cents = BigInt(value || 0);
        const absolute = cents < 0n ? -cents : cents;
        return (cents < 0n ? '-' : '') + absolute / 100n + '.' + String(absolute % 100n).padStart(2, '0');
      },
      async read() {
        this.data = result(await Axios.get(endpoint, {baseURL: '', params: {
          ...params('overview'), employee: this.employee,
          month: this.month,
          month_page: this.monthPage,
          review_state: this.reviewState, review_page: this.reviewPage, closed_page: this.closedPage
        }}));
        if (this.data && !this.data[this.tab==='evidence'?'review':this.tab]) {
          this.tab = ['personal', 'manage', 'review'].find((name) => !!this.data[name]) || 'personal';
        }
        if (this.data && this.data.manage && this.data.manage.stacking) {
          const policy = this.data.manage.stacking;
          this.stacking = {referralAvailable: !!this.data.manage.referral_available, discounted: Number(policy.exclude_discounted) === 1, other: Number(policy.exclude_other_owner) === 1};
        }
        if (this.data && this.data.manage && !this.options.staff.length) {
          await Promise.all(['staff', 'client', 'product'].map((type) => this.lookup(type, '')));
        }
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
      async lookup(type, keyword, productId) {
        if (!['staff', 'client', 'product', 'cycle'].includes(type)) return;
        keyword = typeof keyword === 'string' ? keyword : '';
        const ticket = ++this.lookupSeq[type];
        try {
          const found = result(await Axios.get(endpoint, {baseURL: '', params: {...params('lookup'), type, keyword,
            product_id: productId || undefined}}));
          if (ticket === this.lookupSeq[type]) this.options[type] = found || [];
        } catch (_) {
          if (ticket !== this.lookupSeq[type]) return;
          this.options[type] = [];
          this.error = '搜索失败，请检查列表权限后重试';
        }
      },
      loadCycleOptions() {
        this.cycle.cycle_name = '';
        this.options.cycle = [];
        if (this.cycle.product_id) this.lookup('cycle', '', this.cycle.product_id);
      },
      requestAssignment(form, message) {
        if (this.busy || !this.validate(form)) return;
        this.pendingAssignment = {form: {...form, client_ids: form.client_ids ? [...form.client_ids] : undefined}, message};
        this.confirmVisible = true;
      },
      async confirmAssignment() {
        if (!this.pendingAssignment || this.busy) return;
        const pending = this.pendingAssignment;
        this.confirmVisible = false;
        this.pendingAssignment = null;
        await this.mutate('manage', pending.form, pending.message);
      },
      changeMonth() {
        this.monthPage = 1;
        this.load();
      },
      turnMonth(page) {
        const selected = typeof page === 'number' ? page : page.current;
        if (!Number.isInteger(selected) || selected < 1 || this.busy) return;
        this.monthPage = selected;
        this.load();
      },
      selectReviewState() {
        this.reviewPage = 1;
        this.load();
      },
      reviewTurn(page) {
        page = typeof page === 'number' ? page : page.current;
        if (this.busy || !this.data || !this.data.review || page < 1 || page > this.data.review.pages) return;
        this.reviewPage = page;
        this.load();
      },
      closedTurn(page) {
        page = typeof page === 'number' ? page : page.current;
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
      async saveStacking() {
        const form = {form: 'stacking', exclude_discounted: Number(this.stacking.discounted)};
        if (this.stacking.referralAvailable) form.exclude_other_owner = Number(this.stacking.other);
        await this.mutate('manage', form, '叠加规则已保存。');
      },
      async mutate(action, form, message, afterSave) {
        if (this.busy) return;
        if (!this.validate(form)) return;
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
        if (!this.validate({form: 'withdraw', ...this.withdrawal})) return;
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
