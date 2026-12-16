(() => {
  'use strict';
  // Match the complete stock Vue branch before V10 mounts its registration app.
  // The host owns the controls, validation, captcha and submission.
  const branch = document.querySelector('#regist .form-main template[v-if="showSale"]');
  const inner = branch?.content.querySelector('template[v-if="checked1"]');
  const input = inner?.content.querySelector('el-input[v-model="customfield.sale_number"][v-if="register_select_sale == 0"]');
  if (!input || !branch.content.querySelector('el-checkbox[v-model="checked1"]') ||
      !inner.content.querySelector('el-select[v-model="customfield.sale_number"][v-else]')) return;
  branch.content.querySelector('el-checkbox[v-model="checked1"]').classList.add('six-sales-toggle');
  input.classList.add('six-sales-code');
  input.setAttribute('autocapitalize', 'none');
  input.setAttribute('autocorrect', 'off');
  input.setAttribute('spellcheck', 'false');
  input.setAttribute('label', '销售邀请码');
  input.removeAttribute(':placeholder');
  input.setAttribute('placeholder', '请输入销售提供的 32 位邀请码');
  input.setAttribute('aria-label', '销售邀请码');
  input.setAttribute('v-if', 'true');
  branch.setAttribute('v-if', 'true');
})();
