const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const crypto = require('node:crypto').webcrypto;

const script = fs.readFileSync('public/plugins/addon/six_distribution/template/admin/assets/sales.js', 'utf8');
const stored = new Map();
const applications = new Map();
const posts = [];
let loseReply = true;
let nextReply = null;
let staffId = 7;
let app;
const sessionStorage = {
  getItem: key => stored.get(key) || null,
  setItem: (key, value) => stored.set(key, value),
  removeItem: key => stored.delete(key)
};
const axios = {
  get: async () => ({data: {status: 200, data: {
    personal: {staff_id: staffId, statement: {available: '60'}, requests: []}, review: null
  }}}),
  post: async (_url, form) => {
    posts.push({...form});
    if (nextReply) { const result = nextReply; nextReply = null; if (result.reject) throw {data: result.data}; return result; }
    if (applications.has(form.request_key)) {
      const state = applications.get(form.request_key);
      return {data: state === 'pending'
        ? {status: 200, data: {id: 1}}
        : {status: 400, data: {application_closed: true}, msg: '原提现申请已驳回，未生成新申请。核对记录后可重新提交。'}};
    }
    applications.set(form.request_key, 'pending');
    if (loseReply) { loseReply = false; throw new Error('Network Error'); }
    return {data: {status: 200, data: {id: 2}}};
  }
};
function boot() {
  const context = {
    window: {location: {pathname: '/admin/plugin'}, crypto, sessionStorage}, Axios: axios,
    comConfig:{},comPagination:{},Vue: function (options) {
      app = {...options.data};
      for (const [name, method] of Object.entries(options.methods)) app[name] = method.bind(app);
    }
  };
  vm.runInNewContext(script, context);
  return app;
}
async function settle() {
  while (app.busy) await new Promise(resolve => setTimeout(resolve, 0));
}
function fill() { app.withdrawal.amount = '40.00'; app.withdrawal.account = 'sample-account'; }

(async () => {
  boot(); await app.load(); fill(); app.sendWithdrawal(); await settle();
  assert.equal(posts.length, 1);
  assert.equal(applications.size, 1);
  assert.equal(stored.size, 1, 'unknown result keeps only the application number for this tab');
  assert.match(app.error, /暂未确认/);

  boot(); await app.load(); fill(); app.sendWithdrawal(); await settle();
  assert.equal(posts.length, 2);
  assert.equal(posts[1].request_key, posts[0].request_key, 'reload retries the same application');
  assert.equal(applications.size, 1, 'the retry does not reserve a second 40 yuan');
  assert.equal(stored.size, 0);
  assert.match(app.message, /已提交/);

  boot(); await app.load(); fill(); app.sendWithdrawal(); await settle();
  const rejectedKey = posts.at(-1).request_key;
  assert.notEqual(rejectedKey, posts[0].request_key, 'a new application gets a new number');
  applications.set(rejectedKey, 'rejected');
  fill();
  app.withdrawal.request_key = rejectedKey;
  app.sendWithdrawal(); await settle();
  assert.equal(app.message, '', 'a rejected old application is not reported as a new one');
  assert.match(app.error, /已驳回/);
  assert.equal(stored.size, 0, 'a resolved conflict permits a new application');
  assert.equal(app.withdrawal.amount, '', 'a processed application cannot be submitted again without deliberate re-entry');
  fill();
  app.sendWithdrawal(); await settle();
  assert.notEqual(posts.at(-1).request_key, rejectedKey);

  fill();
  for (const status of [400, 401, 404, 429]) {
    nextReply = {reject: true, data: {status, msg: '请核对记录'}};
    app.sendWithdrawal(); await settle();
    assert.equal(stored.size, 1, 'a refusal does not confirm the earlier application outcome');
    assert.equal(app.withdrawal.request_key, posts.at(-1).request_key);
  }
  const uncertainKey = posts.at(-1).request_key;
  nextReply = {data: {status: 200, data: {}}};
  app.sendWithdrawal(); await settle();
  assert.equal(posts.at(-1).request_key, uncertainKey);
  assert.equal(stored.size, 1, 'a 200 response without an application ID is still uncertain');
  staffId = 8; await app.read();
  assert.equal(app.withdrawal.request_key, '', 'another employee cannot inherit the first employee request');
  assert.equal(app.withdrawal.amount, '');
  staffId = 7; await app.read();
  assert.equal(app.withdrawal.request_key, uncertainKey, 'returning to the first employee restores only that request number');
  console.log('PASS lost reply, reload, exact retry, rejection and new application');
})().catch(error => { console.error(error); process.exitCode = 1; });
