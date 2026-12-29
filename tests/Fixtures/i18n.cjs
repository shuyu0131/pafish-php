'use strict';
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
module.exports = function initialize(window, locale = 'zh-CN') {
  const root = path.join(__dirname, '../..');
  const fallback = JSON.parse(fs.readFileSync(path.join(root, 'app/Languages/zh-CN.json'), 'utf8'));
  const selected = JSON.parse(fs.readFileSync(path.join(root, `app/Languages/${locale}.json`), 'utf8'));
  const messages = Object.fromEntries(Object.entries({...fallback, ...selected})
    .filter(([key]) => /^(js|common)\./.test(key)));
  window.pafishI18nData = {locale, messages};
  vm.runInNewContext(fs.readFileSync(path.join(root, 'public/js/admin-i18n.js'), 'utf8'), {window});
  return window;
};
