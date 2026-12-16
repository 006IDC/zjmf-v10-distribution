const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const requests = [];
const rows = [
  ...Array.from({length: 51}, (_, i) => ({id: i + 1, state: 'pending'})),
  ...Array.from({length: 50}, (_, i) => ({id: i + 52, state: 'approved'}))
];
let page;
const context = {
  window: {location: {pathname: '/admin/plugin', origin: 'https://example.test'}},
  Axios: {get: async (_, options) => {
    const query = options.params;
    requests.push({...query});
    const selected = rows.filter((row) => row.state === query.review_state);
    const pages = Math.max(1, Math.ceil(selected.length / 50));
    page = Math.min(query.review_page, pages);
    return {data: {status: 200, data: {
      personal: null, manage: null,
      review: {open: selected.slice((page - 1) * 50, page * 50), page, pages, total: selected.length,
        closed: [{id: query.closed_page === 2 ? 1 : 51}], closed_page: query.closed_page,
        closed_pages: 2, closed_total: 51}
    }}};
  }},
  comConfig:{},comPagination:{},Vue: function (options) {
    const instance = {...options.data};
    for (const [name, method] of Object.entries(options.methods)) instance[name] = method.bind(instance);
    context.app = instance;
  }
};
vm.runInNewContext(fs.readFileSync(process.env.SALES_SCRIPT ||
  'public/plugins/addon/six_distribution/template/admin/assets/sales.js', 'utf8'), context);

async function wait() {
  while (context.app.busy) await new Promise((resolve) => setTimeout(resolve, 0));
}

(async () => {
  const app = context.app;
  await app.load();
  assert.equal(requests[0].review_state, 'pending');
  assert.equal(app.data.review.open.length, 50);
  app.reviewTurn(2);
  await wait();
  assert.equal(requests.at(-1).review_page, 2, 'next page sends page 2 to the API');
  assert.equal(app.data.review.open.length, 1, 'request 51 appears on page 2');
  assert.equal(app.data.review.open[0].id, 51);
  app.closedTurn(2);
  await wait();
  assert.equal(requests.at(-1).closed_page, 2, 'older paid records are reachable');
  assert.equal(app.data.review.closed[0].id, 1);
  assert.equal(app.closedPage, 2);
  app.reviewState = 'approved';
  app.selectReviewState();
  await wait();
  assert.equal(requests.at(-1).review_page, 1, 'changing state resets page');
  assert.equal(requests.at(-1).review_state, 'approved');
  assert.equal(app.data.review.open.length, 50);
  app.reviewPage = 2;
  await app.load();
  assert.equal(app.reviewPage, 1, 'empty page falls back to last available page');
  assert.equal(app.data.review.open.length, 50);
  app.checkEmployee(101);
  await wait();
  assert.equal(requests.at(-1).employee, 101, 'staff reconciliation still sends selected employee');
  console.log('PASS review pagination and state selection');
})().catch((error) => { console.error(error); process.exitCode = 1; });
