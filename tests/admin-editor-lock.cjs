'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../public/js/admin-editor-host.js'), 'utf8');
const zh = JSON.parse(fs.readFileSync(path.join(__dirname, '../app/Languages/zh-CN.json'), 'utf8'));

class TestFormData {
  constructor() { this.entries = []; }
  append(key, value) { this.entries.push([String(key), String(value)]); }
  get(key) { const hit = this.entries.find((entry) => entry[0] === key); return hit ? hit[1] : null; }
}

function harness({ lockUrl = '/admin/content/post/7/lock', replies = [], csrf = 'csrf-token' } = {}) {
  const calls = [];
  const intervals = [];
  const cleared = new Set();
  const listeners = {};
  const beacons = [];
  const notices = [];
  const queue = replies.slice();

  const anchorParent = { insertBefore(node) { notices.push(node); node.parentNode = anchorParent; } };
  const anchor = { parentNode: anchorParent };
  const mount = {
    closest(selector) { return selector === '.admin-md-editor' ? anchor : null; },
    setAttribute() {}, removeAttribute() {}, replaceChildren() {}, querySelector() { return null; }
  };
  const field = {
    value: '正文', hidden: true, classList: { add() {} }, selectionStart: 0, selectionEnd: 0,
    dispatchEvent() {}, focus() {}, setRangeText() {}
  };
  const document = {
    getElementById() { return null; },
    querySelector() { return null; },
    createElement(tag) {
      return { tagName: String(tag).toUpperCase(), hidden: true, textContent: '', dataset: {}, className: '',
        attributes: {}, setAttribute(key, value) { this.attributes[key] = value; } };
    },
    head: { appendChild() {} }
  };
  const fetch = (url, init) => {
    const body = init && init.body;
    calls.push({ url, action: body ? body.get('action') : null, token: body ? body.get('token') : null,
      csrf: body ? body.get('_csrf') : null, keepalive: !!(init && init.keepalive) });
    const reply = queue.length ? queue.shift() : { ok: true };
    if (reply && reply.__reject) return Promise.reject(new Error('network down'));
    return Promise.resolve({ ok: true, json: () => Promise.resolve(reply) });
  };
  const navigator = { sendBeacon(url, body) { beacons.push({ url, action: body.get('action'), token: body.get('token') }); return true; } };
  const window = {
    dispatchEvent() {},
    addEventListener(type, fn) { (listeners[type] = listeners[type] || []).push(fn); }
  };
  require('./Fixtures/i18n.cjs')(window);
  class TestCustomEvent { constructor(type, init = {}) { this.type = type; this.detail = init.detail || null; } }
  vm.runInNewContext(source, {
    window, document, navigator, fetch, FormData: TestFormData,
    setInterval(fn, ms) { intervals.push({ fn, ms }); return intervals.length; },
    clearInterval(id) { cleared.add(id); },
    setTimeout, clearTimeout, Event, CustomEvent: TestCustomEvent, AbortController, Promise, Object
  }, { filename: 'admin-editor-host.js' });
  const api = window.PafishEditors.init({ mount, field, type: 'post', lockUrl, csrf });
  const flush = () => new Promise((resolve) => setTimeout(resolve, 0));
  return { api, calls, intervals, cleared, listeners, beacons, notices, flush };
}

let passed = 0;
function check(label, fn) { fn(); passed++; console.log('PASS ' + label); }

(async () => {
  const idle = harness({ lockUrl: '' });
  await idle.api.ready;
  await idle.flush();
  check('Without a lock URL the editor does not acquire or announce an edit lock', () => {
    assert.equal(idle.calls.length, 0);
    assert.equal(idle.notices.length, 0);
  });

  const owner = harness({ replies: [{ ok: true, acquired: true, token: 'a'.repeat(64) }, { ok: true }] });
  await owner.api.ready;
  await owner.flush();
  check('Opening an existing item acquires the edit lock with the CSRF token', () => {
    assert.equal(owner.calls.length, 1);
    assert.equal(owner.calls[0].url, '/admin/content/post/7/lock');
    assert.equal(owner.calls[0].action, 'acquire');
    assert.equal(owner.calls[0].csrf, 'csrf-token');
    assert.equal(owner.intervals.length, 1);
    assert.equal(owner.intervals[0].ms, 30000);
    assert.equal(owner.notices.length, 1);
    assert.equal(owner.notices[0].hidden, false);
    assert.equal(owner.notices[0].textContent, zh['js.editing_lock_mine']);
  });

  await owner.intervals[0].fn();
  await owner.flush();
  check('The heartbeat renews the lease with the token returned by acquire', () => {
    assert.equal(owner.calls.length, 2);
    assert.equal(owner.calls[1].action, 'heartbeat');
    assert.equal(owner.calls[1].token, 'a'.repeat(64));
    assert.equal(owner.notices[0].dataset.tone, 'mine');
  });

  owner.listeners.pagehide.forEach((fn) => fn());
  check('Leaving the page releases the lease through sendBeacon', () => {
    assert.equal(owner.beacons.length, 1);
    assert.equal(owner.beacons[0].action, 'release');
    assert.equal(owner.beacons[0].token, 'a'.repeat(64));
    assert.equal(owner.cleared.size, 1);
  });

  const busy = harness({ replies: [
    { ok: true, acquired: false, token: null, holder: { user_id: 2, user_name: 'Alice', expires_at: '2026-01-01 00:00:00' } },
    { ok: true, acquired: true, token: 'b'.repeat(64) }
  ] });
  await busy.api.ready;
  await busy.flush();
  check('Another holder is announced without blocking editing', () => {
    assert.equal(busy.notices[0].hidden, false);
    assert.equal(busy.notices[0].dataset.tone, 'warn');
    assert.equal(busy.notices[0].textContent, zh['js.editing_locked_by_holder'].replace('{name}', 'Alice'));
    assert.equal(busy.api.getValue(), '正文');
  });
  await busy.intervals[0].fn();
  await busy.flush();
  check('The editor retries acquiring the lock and shows ownership once it succeeds', () => {
    assert.equal(busy.calls[1].action, 'acquire');
    assert.equal(busy.notices[0].hidden, false);
    assert.equal(busy.notices[0].textContent, zh['js.editing_lock_mine']);
  });

  const lost = harness({ replies: [{ ok: true, acquired: true, token: 'c'.repeat(64) }, { ok: false }] });
  await lost.api.ready;
  await lost.flush();
  await lost.intervals[0].fn();
  await lost.flush();
  check('A rejected heartbeat warns that the edit lock was lost', () => {
    assert.equal(lost.notices[0].hidden, false);
    assert.equal(lost.notices[0].dataset.tone, 'warn');
    assert.equal(lost.notices[0].textContent, zh['js.editing_lock_lost']);
    assert.equal(lost.cleared.size, 1);
  });

  const network = harness({ replies: [{ ok: true, acquired: true, token: 'd'.repeat(64) }, { __reject: true }, { ok: false }] });
  await network.api.ready;
  await network.flush();
  await network.intervals[0].fn();
  await network.flush();
  check('A transient heartbeat failure keeps the lease until the next tick', () => {
    assert.equal(network.calls[1].action, 'heartbeat');
    assert.equal(network.notices[0].textContent, zh['js.editing_lock_retry']);
    assert.equal(network.cleared.size, 0);
  });
  await network.intervals[0].fn();
  await network.flush();
  check('A later rejected heartbeat still reports the lost lock', () => {
    assert.equal(network.calls[2].action, 'heartbeat');
    assert.equal(network.calls[2].token, 'd'.repeat(64));
    assert.equal(network.notices[0].hidden, false);
    assert.equal(network.notices[0].textContent, zh['js.editing_lock_lost']);
  });

  console.log(passed + ' checks passed');
})().catch((error) => { console.error(error); process.exitCode = 1; });
