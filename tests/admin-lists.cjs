'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

function target(props = {}) {
  const listeners = {};
  return Object.assign(props, {
    addEventListener(name, fn) { (listeners[name] ??= []).push(fn); },
    emit(name, node = this) { listeners[name]?.forEach(fn => fn({target: node})); }
  });
}

function exercise(withViewport) {
  const phone = target({matches: true});
  const viewport = target({offsetTop: 0, offsetLeft: 0, width: 390, height: 800});
  const window = target({visualViewport: withViewport ? viewport : undefined, innerWidth: 390, innerHeight: 800});
  const field = {matches: () => true, getBoundingClientRect: () => ({top: 270, bottom: 330})};
  const trigger = {getBoundingClientRect: () => ({right: 380, top: 410, bottom: 454}), setAttribute() {}, remove() {}};
  const action = {matches: () => false};
  const container = {children: [action], closest() {}, classList: {add() {}, remove() {}}, append(...nodes) { this.children = nodes; }};
  const menu = target({
    open: true, previousElementSibling: trigger, scrollTop: 0,
    style: {setProperty(key, value) { this[key] = value; }},
    get offsetHeight() { return Math.min(300, parseFloat(this.style['--popup-height'])); },
    get offsetWidth() { return Math.min(250, parseFloat(this.style['--popup-width'])); },
    get clientHeight() { return this.offsetHeight; },
    matches() { return this.open; }, contains(node) { return node === this || node === field; },
    hidePopover() { this.open = false; this.emit('toggle'); }, remove() {}, append() {}
  });
  const template = {content: {firstElementChild: {cloneNode: () => trigger}}};
  const document = target({getElementById: id => id === 'adminMoreTemplate' ? template : null,
    querySelector: () => null, querySelectorAll: selector => selector.startsWith('.admin-posts-table') ? [container] : [],
    createElement: () => menu, activeElement: null});
  vm.runInNewContext(fs.readFileSync(__dirname + '/../public/js/admin-lists.js', 'utf8'), {
    window, document, matchMedia: () => phone, HTMLElement: {prototype: {showPopover() {}}},
    ResizeObserver: class { observe() {} unobserve() {} },
    get innerWidth() { return window.innerWidth; }, get innerHeight() { return window.innerHeight; }
  });
  menu.emit('toggle');
  assert.equal(menu.style.top, '459px');
  assert.equal(menu.style.left, '130px');
  document.activeElement = field;
  Object.assign(viewport, {width: 210, height: 230, offsetTop: 80, offsetLeft: 45});
  window.innerHeight = 230;
  viewport.emit('resize');
  window.emit('resize');
  document.emit('scroll');
  assert.equal(menu.open, true);
  assert.equal(menu.style.top, withViewport ? '88px' : '8px');
  assert.equal(menu.style.left, withViewport ? '53px' : '130px');
  assert.equal(menu.style['--popup-height'], '214px');
  assert.ok(menu.scrollTop > 0);
  document.activeElement = null;
  viewport.offsetTop = 120;
  viewport.emit('scroll');
  if (withViewport) assert.equal(menu.style.top, '128px');
  document.emit('scroll', menu);
  assert.equal(menu.open, true);
  document.emit('scroll');
  assert.equal(menu.open, false);
  phone.matches = false;
  phone.emit('change');
  assert.deepEqual(container.children, [action]);
}
exercise(true);
exercise(false);
console.log('PASS mobile action menu, keyboard, viewport offsets, scroll dismissal and desktop restoration');
