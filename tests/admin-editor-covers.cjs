'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

// Run the real editor script with isolated controls, timers and queued HTTP replies.
const source = fs.readFileSync(path.join(__dirname, '../public/js/admin-editor.js'), 'utf8');
function editor(initial = {}) {
  const nodes = new Map();
  function node(selector) {
    if (selector === '#catSearch' || selector === '#markdownMount') return null;
    if (!nodes.has(selector)) {
      const attrs = new Map(), handlers = new Map();
      nodes.set(selector, {
        value: '', checked: false, hidden: false, dataset: {}, style: {}, textContent: '',
        classList: { add() {}, remove() {}, toggle() {} },
        setAttribute(key, value) { attrs.set(key, String(value)); },
        getAttribute(key) { return attrs.has(key) ? attrs.get(key) : null; },
        removeAttribute(key) { attrs.delete(key); },
        set src(value) { attrs.set('src', value); },
        addEventListener(type, fn) { if (!handlers.has(type)) handlers.set(type, []); handlers.get(type).push(fn); },
        dispatchEvent(event) { for (const fn of handlers.get(event.type) || []) fn(event); },
        querySelector: node, querySelectorAll() { return []; }, contains() { return false; }
      });
    }
    return nodes.get(selector);
  }
  const data = { title: 'Fixture', slug: 'fixture', content: '![body](/uploads/first.png)',
    contentFormat: 'markdown', template: 'default', coverUrl: '', coverAuto: true,
    autoCoverUrl: '/uploads/first.png', customFields: [], ...initial };
  node('#fTitle').value = data.title;
  node('#fContent').value = data.content;
  node('#fContentFormat').value = data.contentFormat;
  node('#fTemplate').value = data.template;
  node('#fAllowComments').checked = true;
  const timers = [], requests = [];
  const document = { readyState: 'complete', querySelector: node, querySelectorAll() { return []; },
    getElementById(id) { return node('#' + id); }, addEventListener() {} };
  const window = { PAFISH_EDITOR_DATA: { initial: data, isEdit: true, saveUrl: '/fixture' },
    addEventListener() {}, crypto: { randomUUID: () => 'fixture-request-token' } };
  require('./Fixtures/i18n.cjs')(window);
  vm.runInNewContext(source, { window, document, URL, URLSearchParams, Event,
    localStorage: { getItem() { return null; }, setItem() {} },
    setInterval(fn) { timers.push(fn); }, setTimeout, clearTimeout,
    fetch(url, options) { return new Promise(resolve => requests.push({
      payload: new URLSearchParams(options.body),
      reply(data) { resolve({ json: async () => ({ ok: true, ...data }) }); }
    })); }
  }, { filename: 'admin-editor.js' });
  return { node, requests, tick: () => timers[0]() };
}
const flush = () => new Promise(resolve => setImmediate(resolve));
let passed = 0;
function check(label, fn) { fn(); passed++; console.log('PASS ' + label); }
(async () => {
  const versioned = editor();
  versioned.node('#fContentVersion').value = '1';
  versioned.node('#fTitle').value = 'First edit';
  versioned.tick();
  versioned.requests[0].reply({ contentVersion: 2 }); await flush();
  versioned.tick();
  check('A version bump alone does not schedule another autosave', () => assert.equal(versioned.requests.length, 1));
  versioned.node('#fTitle').value = 'Second edit';
  versioned.tick();
  versioned.node('#fTitle').value = 'While saving';
  versioned.requests[1].reply({ contentVersion: 3 }); await flush();
  versioned.tick();
  check('Typing during autosave remains dirty with the returned version', () => {
    assert.equal(versioned.requests[2].payload.get('content_version'), '3');
    assert.equal(versioned.requests[2].payload.get('title'), 'While saving');
  });
  const e = editor();
  check('Opening an automatic cover keeps its address empty and its preview visible', () => {
    assert.equal(e.node('#fCoverUrl').value, '');
    assert.equal(e.node('#fAutoCover').checked, true);
    assert.equal(e.node('[data-cover-preview] img').getAttribute('src'), '/uploads/first.png');
    e.tick(); assert.equal(e.requests.length, 0);
  });
  e.node('#fContent').value = 'No body images'; e.tick();
  e.requests[0].reply({ coverUrl: '', coverAuto: false }); await flush();
  check('Autosave removes the old derived preview when the body has no images', () => {
    assert.equal(e.node('#btnCoverPicker').getAttribute('data-auto-cover'), '');
    assert.equal(e.node('[data-cover-preview] img').getAttribute('src'), null);
    assert.equal(e.node('[data-cover-preview]').hidden, true);
    assert.equal(e.node('#fAutoCover').checked, true);
  });
  e.node('#fContent').value = '![new](/uploads/new.png)'; e.tick();
  e.requests[1].reply({ coverUrl: '/uploads/new.png', coverAuto: true }); await flush();
  check('Repeated autosaves never submit a derived URL as a manual cover', () => {
    assert.equal(e.node('#fCoverUrl').value, '');
    assert.equal(e.node('[data-cover-preview] img').getAttribute('src'), '/uploads/new.png');
    e.node('#fTitle').value = 'Changed'; e.tick();
    assert.equal(e.requests[2].payload.get('cover_url'), '');
    assert.equal(e.requests[2].payload.get('auto_cover'), '1');
  });
  e.node('#fCoverUrl').value = '/uploads/manual.png';
  e.node('#fCoverUrl').dispatchEvent(new Event('input'));
  e.node('#fAutoCover').checked = false;
  e.requests[2].reply({ coverUrl: '/uploads/new.png', coverAuto: true }); await flush();
  check('An older autosave response preserves manual changes made during the request', () => {
    assert.equal(e.node('#fCoverUrl').value, '/uploads/manual.png');
    assert.equal(e.node('#fAutoCover').checked, false);
    assert.equal(e.node('[data-cover-preview] img').getAttribute('src'), '/uploads/manual.png');
  });
  e.node('#btnCoverClear').dispatchEvent(new Event('click'));
  check('Removing a cover clears both sources and disables automatic fallback', () => {
    assert.equal(e.node('#fCoverUrl').value, '');
    assert.equal(e.node('#btnCoverPicker').getAttribute('data-auto-cover'), '');
    assert.equal(e.node('#fAutoCover').checked, false);
  });
  const mixed = editor({ coverUrl: '/uploads/manual.png', coverAuto: true, autoCoverUrl: '' });
  mixed.node('#fTitle').value = 'Mixed'; mixed.tick();
  mixed.requests[0].reply({ coverUrl: '/uploads/manual.png', coverAuto: false }); await flush();
  check('Manual covers remain explicit while automatic fallback stays enabled', () => {
    assert.equal(mixed.node('#fCoverUrl').value, '/uploads/manual.png');
    assert.equal(mixed.node('#fAutoCover').checked, true);
    assert.equal(mixed.node('[data-cover-preview] img').getAttribute('src'), '/uploads/manual.png');
    mixed.tick(); assert.equal(mixed.requests.length, 1);
  });
  console.log(passed + ' checks passed');
})().catch(error => { console.error(error); process.exitCode = 1; });
