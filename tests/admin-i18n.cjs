'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const initialize = require('./Fixtures/i18n.cjs');
let passed = 0;
function check(label, callback) { callback(); passed++; console.log('PASS ' + label); }
const zh = initialize({});
const en = initialize({}, 'en');
check('Chinese browser translation', () => assert.equal(zh.pafishT('common.save'), '保存'));
check('English browser translation and locale', () => {
  assert.equal(en.pafishT('common.save'), 'Save');
  assert.equal(en.pafishI18n.locale, 'en');
});
check('Unknown translation returns its key', () => assert.equal(en.pafishT('missing.key'), 'missing.key'));
check('Complete confirmation messages preserve English word order', () => assert.equal(en.pafishT('js.confirm_bulk_user_action', {action:'Disable',n:2}), 'Apply “Disable” to 2 selected users?'));
check('Inherited message properties are ignored', () => {
  assert.equal(en.pafishT('__proto__'), '__proto__');
  assert.equal(en.pafishT('constructor'), 'constructor');
});
check('HTML escaping covers text and quoted attributes', () => assert.equal(en.pafishI18n.escape('<>&"\''), '&lt;&gt;&amp;&quot;&#39;'));
const custom = {pafishI18nData: {locale: 'en', messages: Object.assign(Object.create({inherited: 'unsafe'}), {test: '{name}: {count}'})}};
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../public/js/admin-i18n.js'), 'utf8'), {window: custom});
check('Named substitutions preserve plain text', () => assert.equal(custom.pafishT('test', {name: '<b>item</b>', count: 0}), '<b>item</b>: 0'));
check('Parameter replacement is single pass', () => assert.equal(custom.pafishT('test', {name: '{count}', count: 4}), '{count}: 4'));
check('Inherited parameters are ignored', () => assert.equal(custom.pafishT('test', Object.create({name: 'unsafe'})), '{name}: {count}'));
check('Inherited catalogue messages are ignored', () => assert.equal(custom.pafishT('inherited'), 'inherited'));
check('Browser runtime tolerates absent bootstrap data', () => {
  const window = {};
  vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../public/js/admin-i18n.js'), 'utf8'), {window});
  assert.equal(window.pafishI18n.locale, 'zh-CN');
  assert.equal(window.pafishT('common.save'), 'common.save');
});
console.log(`${passed} checks passed`);
