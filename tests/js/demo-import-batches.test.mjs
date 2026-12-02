import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {resolve} from 'node:path';
import test from 'node:test';
import {JSDOM} from 'jsdom';
import jquery from 'jquery';

const root = resolve(import.meta.dirname, '../..');
const source = await readFile(resolve(root, 'assets/js/demo-import.js'), 'utf8');
const shared = await readFile(resolve(process.env.WEBILIA_UI_PATH || resolve(root, '../webilia-ui'), 'dist/js/demo-import.js'), 'utf8');
function progress(n, extra = {}) {
    return {pending: true, session: 'saved', status: 'newAJAX', stage: 'content', processed: n, total: 41,
        counts: {successful: n, skipped: 0, failed: 0}, resumable: true, ...extra};
}
function harness(responses, status = {pending: false}, realUI = false, product = '') {
    const scope = value => product ? value.replace(/\bwui\b/g, product + '-wui').replace(/WebiliaUI/g, product.toUpperCase() + 'WebiliaUI') : value;
    const dom = new JSDOM(scope(`<div class="js-wui-di-page" data-ajax-url="/admin-ajax.php" data-ajax-nonce="fresh">
        <form class="js-wui-di-import-form" data-selected="0" data-demo-name="Starter"><button class="js-wui-di-import-button">Import</button></form>
        <button class="js-wui-di-setup-continue">Continue</button><button class="js-wui-di-content-restart">Restart</button>
        <div class="js-wui-di-step-panel" data-step="content"><ul class="js-wui-di-content-log"></ul></div>
        <div class="js-wui-di-step-panel" data-step="done"><h2 class="js-wui-di-done-title"></h2><p class="js-wui-di-done-message"></p></div>
        <li class="wui-di__timeline-item"></li>
        </div>`), {runScripts: 'outside-only', url: 'https://site.test/'});
    const w = dom.window;
    const $ = jquery(w);
    w.jQuery = $;
    w.requestAnimationFrame = callback => callback();
    w.webiliaWPImportLabels = {resume: 'Resume', discard: 'Discard', progress: '%1$s: %2$d/%3$d processed; %4$d successful, %5$d skipped, %6$d failed.',
        pending: 'Pending import', discarded: 'Discarded. Imported content was kept.', error_connection: 'Connection failed'};
    if (product) {
        w.webiliaWPImportConfig = {className: scope('wui'), ui: scope('WebiliaUI'), labels: product + 'webiliaWPImportLabels'};
        w[product + 'webiliaWPImportLabels'] = w.webiliaWPImportLabels;
        delete w.webiliaWPImportLabels;
    }
    const requests = [], timers = [];
    const timeout = w.setTimeout.bind(w);
    w.setTimeout = (callback, delay) => {
        if (delay === 500) { timers.push({callback, delay}); return 1; }
        return timeout(callback, delay);
    };
    $.ajax = config => {
        requests.push(config);
        const deferred = $.Deferred();
        const action = config.data.action;
        const response = action.endsWith('import_status') ? status : action.endsWith('discard_import') ? {pending: false} : responses.shift();
        assert.ok(response, 'Each request has an expected response');
        if (response.httpError) deferred.reject({responseJSON: response.httpError, responseText: JSON.stringify(response.httpError)});
        else deferred.resolve(response);
        return deferred.promise();
    };
    let adapter;
    if (realUI) w.eval(scope(shared));
    else w.WebiliaUI = {demoImport: {init(element, options) { adapter = options; }}};
    w.eval(source);
    return {w, $, requests, timers, adapter, close: () => w.close()};
}

test('batch requests wait 500 ms, use saved session, and report final counts', () => {
    const complete = progress(41, {status: 'completed', pending: false, title: 'Done', message: 'Imported'});
    const h = harness([progress(20), progress(40), progress(41), complete]);
    const payload = {action: 'import_demo_data', selected: 0, security: 'old'};
    let result;
    h.adapter.request({data: payload}).done(data => { result = data; });
    assert.equal(h.requests.length, 2);
    assert.equal(result, undefined);
    assert.match(h.w.document.querySelector('[role="status"]').textContent, /20\/41/);
    for (let i = 0; i < 3; i++) {
        assert.equal(h.timers.length, 1);
        assert.equal(h.timers[0].delay, 500);
        h.timers.shift().callback();
    }
    assert.equal(result.status, 'completed');
    assert.equal(h.timers.length, 0);
    assert.equal(h.requests[2].data.session, 'saved');
    assert.equal(h.requests[2].data.security, 'fresh');
    assert.deepEqual(payload, {action: 'import_demo_data', selected: 0, security: 'old'});
    assert.match(h.w.document.querySelector('[role="status"]').textContent, /41\/41.*41 successful, 0 skipped, 0 failed/);
    h.close();
});

test('failure stops requests; Resume uses saved state and Discard preserves content', () => {
    const failed = progress(21, {error: 'Record 21 failed', counts: {successful: 20, skipped: 0, failed: 1}});
    const h = harness([progress(20), {httpError: failed}, progress(40)]);
    h.adapter.request({data: {action: 'import_demo_data', selected: 0}});
    h.timers.shift().callback();
    assert.equal(h.timers.length, 0);
    const buttons = [...h.w.document.querySelector('.notice').querySelectorAll('button')];
    assert.equal(buttons[0].textContent, 'Resume');
    assert.equal(buttons[0].hidden, false);
    assert.equal(buttons[1].hidden, false);
    assert.match(h.w.document.querySelector('[role="alert"]').textContent, /Record 21 failed/);
    buttons[0].click();
    assert.equal(h.requests.at(-1).data.session, 'saved');
    assert.equal(h.requests.at(-1).data.selected, undefined);
    assert.equal(buttons[0].hidden, true);
    h.close();
    const restored = harness([], failed);
    const discard = [...restored.w.document.querySelector('.notice').querySelectorAll('button')][1];
    discard.click();
    assert.equal(restored.requests.at(-1).data.action, 'webilia_wp_demo_discard_import');
    assert.equal(restored.requests.at(-1).data.session, 'saved');
    assert.match(restored.w.document.querySelector('[role="status"]').textContent, /Imported content was kept/);
    restored.close();
});

test('page reload offers recovery and blocks changing demos until discard', () => {
    const h = harness([], progress(20));
    const event = new h.w.Event('submit', {bubbles: true, cancelable: true});
    h.w.document.querySelector('form').dispatchEvent(event);
    assert.equal(event.defaultPrevented, true);
    assert.equal(h.requests.length, 1);
    assert.equal(h.w.document.querySelector('.notice button').hidden, false);
    h.close();
});

test('malformed server responses stop instead of creating an endless batch loop', () => {
    const h = harness([{unexpected: true}]);
    let failed = false;
    h.adapter.request({data: {action: 'import_demo_data', selected: 0}}).fail(() => { failed = true; });
    assert.equal(failed, true);
    assert.equal(h.timers.length, 0);
    assert.match(h.w.document.querySelector('[role="alert"]').textContent, /Connection failed/);
    h.close();
});

test('real shared UI completes through the batch adapter', () => {
    const complete = progress(41, {status: 'completed', pending: false, title: 'Done', message: 'All imported'});
    const h = harness([progress(20), complete], {pending: false}, true);
    h.$('form').trigger('submit');
    h.w.document.querySelector('.js-wui-di-setup-continue').click();
    assert.equal(h.requests.length, 2);
    h.timers.shift().callback();
    assert.equal(h.w.document.querySelector('.js-wui-di-page').dataset.pageState, 'done');
    assert.equal(h.w.document.querySelector('.js-wui-di-done-message').textContent, 'All imported');
    h.close();
});

for (const product of ['lsdrc', 'plc']) {
    test(`${product} scoped importer advances from setup and completes without a native form submission`, () => {
        const complete = progress(41, {status: 'completed', pending: false, title: 'Done', message: 'All imported'});
        const h = harness([progress(20), complete], {pending: false}, true, product);
        const event = h.$.Event('submit');
        h.$('form').trigger(event);
        assert.equal(event.isDefaultPrevented(), true);
        h.w.document.querySelector(`.js-${product}-wui-di-setup-continue`).click();
        assert.equal(h.requests.length, 2);
        h.timers.shift().callback();
        assert.equal(h.w.document.querySelector(`.js-${product}-wui-di-page`).dataset.pageState, 'done');
        assert.match(h.w.document.querySelector('[role="status"]').textContent, /41\/41/);
        assert.equal(h.w.document.querySelector('.notice button').textContent, 'Resume');
        h.close();
    });

    test(`${product} scoped recovery blocks a fresh import and resumes the saved session`, () => {
        const complete = progress(41, {status: 'completed', pending: false, title: 'Done', message: 'Resumed'});
        const h = harness([complete], progress(20), true, product);
        const event = new h.w.Event('submit', {bubbles: true, cancelable: true});
        h.w.document.querySelector('form').dispatchEvent(event);
        assert.equal(event.defaultPrevented, true);
        h.w.document.querySelector('.notice button').click();
        assert.equal(h.requests.at(-1).data.session, 'saved');
        assert.equal(h.w.document.querySelector(`.js-${product}-wui-di-done-message`).textContent, 'Resumed');
        assert.equal(h.w.document.querySelector(`.${product}-wui-di__timeline-item`).classList.contains('is-done'), true);
        h.close();
    });
}
