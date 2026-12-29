'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const window = {};
require('./Fixtures/i18n.cjs')(window);
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../public/js/admin-editor-host.js'), 'utf8'), {window, URL});
const editors = window.PafishEditors;
function control() {
  const handlers = {}, attributes = {};
  return {
    value: '', hidden: true, textContent: '', focused: false,
    addEventListener(type, handler) { handlers[type] = handler; },
    emit(type) { handlers[type]({preventDefault() {}, stopPropagation() {}}); },
    setAttribute(name, value) { attributes[name] = value; },
    removeAttribute(name) { delete attributes[name]; },
    getAttribute(name) { return attributes[name]; },
    focus() { this.focused = true; }
  };
}
const url = control(), alt = control(), error = control(), form = control();
form.querySelector = selector => ({'[name="url"]': url, '[name="alt"]': alt, '[data-media-url-error]': error})[selector];
form.reset = () => { url.value = ''; alt.value = ''; };
const selected = [];
const binding = editors.bindImageUrl({querySelector: () => form}, (...args) => selected.push(args));
let passed = 0;
function check(label, fn) { fn(); passed++; console.log('PASS ' + label); }

check('Invalid image URLs stay in the form with an accessible error and never insert', () => {
  for (const value of ['', 'javascript:alert(1)', 'data:image/svg+xml,<svg/>', 'vbscript:test', 'file:///image.png',
    'blob:https://example.test/id', '//example.test/image.png', '/\\example.test/image.png', 'image.png',
    'https://', 'https://exa mple.test/image.png', '/image\n.png', '/image\u0000.png', '/a/..//example.test/image.png',
    '/%2e%2e//example.test/image.png', '/' + 'a'.repeat(2048)]) {
    url.value = value; form.emit('submit');
    assert.equal(selected.length, 0, value);
    assert.equal(error.hidden, false, value);
    assert.equal(url.getAttribute('aria-invalid'), 'true', value);
    assert.equal(url.focused, true, value);
  }
});
check('Editing the URL clears the old validation error', () => {
  url.emit('input');
  assert.equal(error.hidden, true);
  assert.equal(url.getAttribute('aria-invalid'), undefined);
});
check('HTTP, HTTPS, CDN URLs without extensions and local image paths can be inserted', () => {
  const cases = [
    [' HTTPS://images.test/photo (1).png?q=a&b=c ', 'https://images.test/photo%20(1).png?q=a&b=c'],
    ['http://images.test/render?id=12&token=abc', 'http://images.test/render?id=12&token=abc'],
    ['/uploads/图片 test.png', '/uploads/%E5%9B%BE%E7%89%87%20test.png']
  ];
  for (const [value, expected] of cases) {
    url.value = value; alt.value = ' A [caption].png '; form.emit('submit');
    const picked = selected.at(-1);
    assert.equal(picked[0], expected);
    assert.equal(picked[1], 'image/*');
    assert.equal(picked[3].alt, 'A [caption].png');
    assert.equal(error.hidden, true);
  }
});
check('Markdown preserves explicit alternative text and escapes brackets and URL delimiters', () => {
  assert.equal(editors.mediaMarkdown('https://images.test/a )<.png?x=1&y=2', 'image/*', '', {alt: 'A [caption].png'}),
    '![A \\[caption\\].png](https://images.test/a%20%29%3C.png?x=1&y=2)');
  assert.equal(editors.mediaMarkdown('/uploads/test.png', 'image/*', '', {alt: ''}), '![](/uploads/test.png)');
});
check('Existing upload labels and attachment links keep their behavior', () => {
  assert.equal(editors.mediaMarkdown('/uploads/photo.png', 'image/png', 'photo.png'), '![photo](/uploads/photo.png)');
  assert.equal(editors.mediaMarkdown('/uploads/report.pdf', 'application/pdf', 'report.pdf'), '[report](/uploads/report.pdf)');
});
check('Reopening the image URL form clears values and validation state', () => {
  url.value = 'javascript:test'; form.emit('submit'); binding.reset();
  assert.equal(url.value, ''); assert.equal(alt.value, '');
  assert.equal(error.hidden, true); assert.equal(url.getAttribute('aria-invalid'), undefined);
});
console.log(passed + ' checks passed');
