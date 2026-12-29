'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../public/js/admin-editor-host.js'), 'utf8');

function harness({format = 'markdown', content = '', isNew = false, selected = 'rich', editorFormat = 'html', pluginError = false} = {}) {
  const formatField = { value: format, dataset: { editorNew: isNew ? '1' : '0' } };
  const status = { hidden: true, textContent: '' };
  const mount = {
    closest() { return null; },
    setAttribute() {}, removeAttribute() {}, replaceChildren() {}, querySelector() { return null; }
  };
  const field = {
    value: content, hidden: true, classList: { add() {} }, selectionStart: 0, selectionEnd: 0,
    dispatchEvent() {}, focus() {}, setRangeText(text, start, end) {
      this.value = this.value.slice(0, start) + text + this.value.slice(end);
    }
  };
  const descriptor = { textContent: JSON.stringify({ selected, providers: [
    { id: 'rich', format: editorFormat, scripts: [], styles: [] }
  ] }) };
  const document = {
    getElementById(id) { return id === 'editorProviders' ? descriptor : id === 'fContentFormat' ? formatField : null; },
    querySelector(selector) { return selector === '[data-editor-status]' ? status : null; },
    createElement() { throw new Error('No assets are expected in this fixture'); },
    head: { appendChild() {} }
  };
  const readyEvents = [];
  const window = { dispatchEvent(event) { readyEvents.push(event); } };
  require('./Fixtures/i18n.cjs')(window);
  class TestCustomEvent { constructor(type, init = {}) { this.type = type; this.detail = init.detail || null; } }
  vm.runInNewContext(source, { window, document, Event, CustomEvent: TestCustomEvent, AbortController, Promise, Object,
    setTimeout, clearTimeout
  }, { filename: 'admin-editor-host.js' });
  let pluginStarted = 0;
  let pluginFormat = null;
  window.PafishEditors.register('rich', options => {
    pluginStarted++;
    if (pluginError) throw new Error('Fixture editor failed to start');
    pluginFormat = options.format;
    let value = options.field.value;
    return {
      getValue() { return value; }, destroy() {},
      replaceAll(text) { value = String(text); options.onChange(value, 'html'); },
      getSelection() { return { text: 'selected', start: 2, end: 10, format: pluginFormat }; },
      insertSelection(text) { value = String(text); options.onChange(value); },
      insert(text) { value += text; options.onChange(value); }, focus() {}
    };
  });
  let markdownStarted = 0;
  window.PAFISH_MARKDOWN_EDITOR = { init(options) {
    markdownStarted++;
    return {
      getValue() { return options.field.value; }, destroy() {},
      getSelection() { return { text: '', start: 0, end: 0, format: options.getFormat() }; },
      insertValue(text) { options.field.value = text; options.onChange(text); },
      insert(text) { options.field.value += text; options.onChange(options.field.value); },
      focus() {}
    };
  } };
  return { api: window.PafishEditors.init({ mount, field, type: 'post' }), mount, field, formatField, status, readyEvents,
    pluginStarted: () => pluginStarted, pluginFormat: () => pluginFormat, markdownStarted: () => markdownStarted };
}

let passed = 0;
function check(label, fn) { fn(); passed++; console.log('PASS ' + label); }
(async () => {
  const freshHtml = harness({ isNew: true, content: '', format: 'markdown', editorFormat: 'html' });
  await freshHtml.api.ready;
  check('A new empty document adopts the configured rich editor format', () => {
    assert.equal(freshHtml.formatField.value, 'html');
    assert.equal(freshHtml.pluginStarted(), 1);
    assert.equal(freshHtml.pluginFormat(), 'html');
  });
  check('The host exposes a selection and replacement interface to editor clients', () => {
    assert.deepEqual({ ...freshHtml.api.getSelection() }, { text: 'selected', start: 2, end: 10, format: 'html' });
    freshHtml.api.insert('replacement');
    assert.equal(freshHtml.api.getValue(), 'replacement');
  });
  check('The host exposes whole-document replacement for editor clients', () => {
    freshHtml.api.replaceAll('whole document');
    assert.equal(freshHtml.api.getValue(), 'whole document');
  });
  check('Editor-ready events identify the selected provider and mount', () => {
    assert.equal(freshHtml.readyEvents.length, 1);
    assert.equal(freshHtml.readyEvents[0].type, 'pafish:editor-ready');
    assert.equal(freshHtml.readyEvents[0].detail.selected, 'rich');
    assert.equal(freshHtml.readyEvents[0].detail.mount, freshHtml.mount);
  });

  const markdownInHtmlEditor = harness({ format: 'markdown', content: '**keep me**', isNew: false, editorFormat: 'html' });
  await markdownInHtmlEditor.api.ready;
  check('An HTML plugin opens an existing Markdown body without changing it yet', () => {
    assert.equal(markdownInHtmlEditor.pluginStarted(), 1);
    assert.equal(markdownInHtmlEditor.markdownStarted(), 0);
    assert.equal(markdownInHtmlEditor.api.selected(), 'rich');
    assert.equal(markdownInHtmlEditor.api.getValue(), '**keep me**');
    assert.equal(markdownInHtmlEditor.formatField.value, 'markdown');
  });

  const htmlInMarkdownEditor = harness({ format: 'html', content: '<p>keep me</p>', isNew: false, editorFormat: 'markdown' });
  await htmlInMarkdownEditor.api.ready;
  check('A Markdown plugin never opens existing HTML and the source remains intact', () => {
    assert.equal(htmlInMarkdownEditor.pluginStarted(), 0);
    assert.equal(htmlInMarkdownEditor.api.selected(), 'default');
    assert.equal(htmlInMarkdownEditor.api.getValue(), '<p>keep me</p>');
    assert.equal(htmlInMarkdownEditor.formatField.value, 'html');
    assert.equal(htmlInMarkdownEditor.field.hidden, false);
  });

  const defaultEditor = harness({ selected: 'default', isNew: true });
  await defaultEditor.api.ready;
  check('The default editor starts without loading plugin resources or showing an error', () => {
    assert.equal(defaultEditor.pluginStarted(), 0);
    assert.equal(defaultEditor.markdownStarted(), 1);
    assert.equal(defaultEditor.status.hidden, true);
  });

  const failedNew = harness({ isNew: true, pluginError: true });
  await failedNew.api.ready;
  check('A failed rich editor restores the Markdown toolbar and format for an empty new document', () => {
    assert.equal(failedNew.api.selected(), 'default');
    assert.equal(failedNew.formatField.value, 'markdown');
    assert.equal(failedNew.markdownStarted(), 1);
    assert.equal(failedNew.api.getValue(), '');
    assert.equal(failedNew.status.hidden, false);
  });

  const failedHtml = harness({ format: 'html', content: '<p>keep HTML</p>', pluginError: true });
  await failedHtml.api.ready;
  check('A failed rich editor preserves an existing HTML body and its format', () => {
    assert.equal(failedHtml.formatField.value, 'html');
    assert.equal(failedHtml.api.getValue(), '<p>keep HTML</p>');
    assert.equal(failedHtml.markdownStarted(), 0);
    assert.equal(failedHtml.field.hidden, false);
  });

  const failedMarkdown = harness({ content: '**keep Markdown**', pluginError: true });
  await failedMarkdown.api.ready;
  check('A failed rich editor preserves an existing Markdown body and its toolbar', () => {
    assert.equal(failedMarkdown.formatField.value, 'markdown');
    assert.equal(failedMarkdown.api.getValue(), '**keep Markdown**');
    assert.equal(failedMarkdown.markdownStarted(), 1);
  });
  console.log(passed + ' checks passed');
})().catch(error => { console.error(error); process.exitCode = 1; });
