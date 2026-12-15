const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const html = fs.readFileSync('public/plugins/addon/six_distribution/template/admin/index.html', 'utf8');
const source = fs.readFileSync('public/plugins/addon/six_distribution/template/admin/assets/sales.js', 'utf8');
assert.equal(/<form\b|<input\b|<select\b|sales\.css/.test(html), false);
for (const tag of ['t-form', 't-form-item', 't-input', 't-select', 't-table', 'com-pagination']) assert.ok(html.includes('<' + tag));
let formDepth = 0;
for (const [tag] of html.matchAll(/<\/?t-form(?:-item)?(?=[\s>])/g)) {
  if (tag === '<t-form') formDepth++;
  if (tag === '</t-form') formDepth--;
  if (tag === '<t-form-item') assert.ok(formDepth > 0, 'TDesign requires a parent form');
}
assert.equal(formDepth, 0);
let app;
vm.runInNewContext(source, {
  window: {location: {pathname: '/admin/plugin'}},
  comConfig:{},comPagination:{},Vue: function (options) { app = {...options.data}; for (const [name, fn] of Object.entries(options.methods)) app[name] = fn.bind(app); }
});
const check = (form, expected) => assert.equal(app.validate(form), expected, JSON.stringify(form));
assert.deepEqual(Object.fromEntries(Object.entries(app.scenes)), {first:'首购',repeat:'复购',renew:'续费',upgrade:'升级'});
assert.ok(html.includes('<template #scene="{row}">{{scenes[row.scene] || row.scene}}</template>'));
check({form:'withdraw',amount:'40.00',account:'sample-account'},true);
check({form:'withdraw',amount:'0',account:'sample-account'},false);
check({form:'withdraw',amount:'40.001',account:'sample-account'},false);
check({form:'withdraw',amount:'40',account:'bad account'},false);
check({form:'staff',staff_id:'12',enabled:'1'},true);
check({form:'staff',staff_id:'0',enabled:'1'},false);
check({form:'owner',client_id:'12',staff_id:'0'},true);
check({form:'owner',client_id:'12',staff_id:'-1'},false);
check({form:'owners',client_ids:['12','13'],staff_id:'2'},true);
check({form:'owners',client_ids:['12','12'],staff_id:'2'},false);
check({form:'owners',client_ids:[],staff_id:'2'},false);
check({form:'rate',product_id:'30',percentage:'100.00'},true);
check({form:'rate',product_id:'30',percentage:'100.01'},false);
check({form:'policy',product_id:'30',first:'20',repeat:'10',renew:'5',upgrade:'3',confirm_days:'30'},true);
check({form:'policy',product_id:'30',first:'101',repeat:'10',renew:'5',upgrade:'3',confirm_days:'30'},false);
check({form:'policy',product_id:'30',first:'20',repeat:'10',renew:'5',upgrade:'3',confirm_days:'366'},false);
check({form:'cycle',product_id:'30',cycle_name:'月付',scene:'renew',percentage:'8',reward:'5',enabled:'1'},true);
check({form:'cycle',product_id:'30',cycle_name:'',scene:'renew',percentage:'8',reward:'5',enabled:'1'},false);
check({form:'cycle',product_id:'30',cycle_name:'月付',scene:'renew',percentage:'8',reward:'10000.01',enabled:'1'},false);
check({form:'recovery',order_id:'9',staff_id:'12',rates:'300:25.00',reference:'original-log-123'},true);
check({form:'recovery',order_id:'9',staff_id:'12',rates:'',reference:'original-log-123'},false);
check({form:'refund',order_id:'9',commission:'4.50',reference:'original-log-123'},true);
check({form:'refund',order_id:'9',commission:'4.501',reference:'original-log-123'},false);
check({form:'decision',id:'9',state:'paid',reference:'proof'},true);
check({form:'decision',id:'9',state:'paid',reference:''},false);
console.log('PASS native forms and validation');
