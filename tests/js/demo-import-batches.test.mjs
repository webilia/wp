import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {resolve} from 'node:path';
import test from 'node:test';
import {JSDOM} from 'jsdom';
import jquery from 'jquery';

const root = resolve(import.meta.dirname, '../..');
const source = await readFile(resolve(root, 'assets/js/demo-import.js'), 'utf8');
const shared = await readFile(resolve(process.env.WEBILIA_UI_PATH || resolve(root, '../webilia-ui'), 'dist/js/demo-import.js'), 'utf8');
const modal = await readFile(resolve(process.env.WEBILIA_UI_PATH || resolve(root, '../webilia-ui'), 'dist/js/modal.js'), 'utf8');
function progress(n, extra = {}) {
    return {pending: true, session: 'saved', demo: 'Business & <Directory>', status: 'newAJAX', stage: 'content', processed: n, total: 41,
        counts: {successful: n, skipped: 0, failed: 0},
        batch: {stage: 'content', counts: {successful: Math.min(n, 20), skipped: 0, failed: 0}, warnings: []},
        resumable: true, ...extra};
}
function harness(responses, status = {pending: false}, realUI = false, product = '') {
    const scope = value => product ? value.replace(/\bwui\b/g, product + '-wui')
        .replace(/\bwui([A-Z])/g, product + 'Wui$1').replace(/WebiliaUI/g, product.toUpperCase() + 'WebiliaUI') : value;
    const dom = new JSDOM(scope(`<div class="js-wui-di-page" data-ajax-url="/admin-ajax.php" data-ajax-nonce="fresh">
        <section class="js-wui-di-step-panel" data-step="select"><div class="wui-di-admin-section-heading"><h2>Select The Demo</h2></div>
        <form class="js-wui-di-import-form" data-selected="0" data-demo-name="Starter"><button class="js-wui-di-import-button">Import</button></form></section>
        <button class="js-wui-di-setup-continue">Continue</button><button class="js-wui-di-content-restart">Restart</button>
        <a class="js-wui-di-step-nav" href="#select">Select The Demo</a>
        <div class="js-wui-di-step-panel" data-step="content"><ul class="js-wui-di-content-log"></ul><div class="wui-di__footer-actions"></div></div>
        <div class="js-wui-di-step-panel" data-step="done"><h2 class="js-wui-di-done-title"></h2><p class="js-wui-di-done-message"></p></div>
        <li class="wui-di__timeline-item"></li>
        </div>`), {runScripts: 'outside-only', url: 'https://site.test/'});
    const w = dom.window;
    const $ = jquery(w);
    w.jQuery = $;
    w.requestAnimationFrame = callback => callback();
    w.webiliaWPImportLabels = {resume: 'Resume', importing: 'Importing', demo: 'Demo: %s', discard: 'Discard', progress: '%1$s: %2$d/%3$d processed; %4$d successful, %5$d skipped, %6$d failed.',
        batch_progress: '%1$s batch: %2$d successful, %3$d skipped, %4$d failed.',
        pending: 'Pending import', discard_title: 'Discard import?', discard_confirm: 'Previously imported content will be kept.',
        paused_demo: 'Your import of %s is paused.', resume_help: 'Resume to continue, or Discard to start again. Your imported content will be kept.',
        resume_unavailable: 'Resume is unavailable. Discard keeps previously imported content.',
        cancel: 'Cancel', close: 'Close dialog', error_connection: 'Connection failed'};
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
        const response = action.endsWith('import_status') ? status : action.endsWith('discard_import') ? responses.shift() || {pending: false} : responses.shift();
        assert.ok(response, 'Each request has an expected response');
        if (response.httpError) deferred.reject({responseJSON: response.httpError, responseText: JSON.stringify(response.httpError)});
        else deferred.resolve(response);
        return deferred.promise();
    };
    let adapter;
    if (realUI) w.eval(scope(shared));
    else w.WebiliaUI = {demoImport: {init(element, options) { adapter = options; }}};
    w.eval(scope(modal));
    w.eval(source);
    const notice = w.document.querySelector('[class*="-di-alert"]');
    const [resume, discard] = notice.querySelectorAll('button');
    return {w, $, requests, timers, adapter, notice, resume, discard, close: () => w.close()};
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

test('failure stops requests; Resume uses saved state and Discard preserves content', async () => {
    const failed = progress(21, {error: 'Record 21 failed', counts: {successful: 20, skipped: 0, failed: 1}});
    const h = harness([progress(20), {httpError: failed}, progress(40)]);
    h.adapter.request({data: {action: 'import_demo_data', selected: 0}});
    h.timers.shift().callback();
    assert.equal(h.timers.length, 0);
    const buttons = [h.resume, h.discard];
    assert.equal(buttons[0].textContent, 'Resume');
    assert.equal(buttons[0].hidden, false);
    assert.equal(buttons[1].hidden, false);
    assert.match(h.w.document.querySelector('[role="alert"]').textContent, /Record 21 failed/);
    buttons[0].click();
    assert.equal(h.requests.at(-1).data.session, 'saved');
    assert.equal(h.requests.at(-1).data.selected, undefined);
    assert.equal(buttons[0].hidden, true);
    assert.equal(buttons[0].style.display, 'none');
    assert.equal(buttons[0].disabled, true);
    h.close();
    const restored = harness([], failed);
    const discard = restored.discard;
    discard.click();
    assert.equal(restored.requests.length, 1, 'Discard waits for confirmation');
    restored.w.document.querySelector('[data-wui-confirm-accept]').click();
    await Promise.resolve();
    assert.equal(restored.requests.at(-1).data.action, 'webilia_wp_demo_discard_import');
    assert.equal(restored.requests.at(-1).data.session, 'saved');
    assert.equal(restored.notice.hidden, true);
    restored.close();
});

test('page reload offers recovery and blocks changing demos until discard', () => {
    const h = harness([], progress(20));
    const event = new h.w.Event('submit', {bubbles: true, cancelable: true});
    h.w.document.querySelector('form').dispatchEvent(event);
    assert.equal(event.defaultPrevented, true);
    assert.equal(h.requests.length, 1);
    assert.equal(h.resume.hidden, false);
    h.close();
});

test('Placora explains legacy recovery without showing invented progress or a duplicated demo suffix', () => {
    const h = harness([], {pending: true, demo: 'Placora Civic Demo', stage: 'prepare', processed: 0, total: 0,
        counts: null, error: 'This import has no saved batch checkpoint.', resumable: false}, true, 'plc');
    assert.equal(h.notice.querySelector('strong').textContent, 'Your import of Placora Civic Demo is paused.');
    assert.equal(h.resume.disabled, true);
    assert.equal(h.discard.disabled, false);
    assert.match(h.notice.textContent, /Resume is unavailable/);
    assert.match(h.notice.querySelector('[role="alert"]').textContent, /no saved batch checkpoint/);
    assert.equal(h.notice.querySelector('[role="status"]').textContent, '');
    assert.equal(h.requests.length, 1, 'Status inspection does not resume or discard the legacy import');
    h.close();
});

test('the friendly alert precedes the selection heading and hides while the import step is visible', async () => {
    const h = harness([progress(40), {httpError: {error: 'Connection lost'}}], progress(20), true, 'lsdrc');
    const select = h.w.document.querySelector('[data-step="select"]');
    const content = h.w.document.querySelector('[data-step="content"]');
    const heading = select.querySelector('.lsdrc-wui-di-admin-section-heading');
    assert.equal(select.firstElementChild, heading);
    assert.equal(heading.firstElementChild, h.notice);
    assert.equal(h.notice.nextElementSibling.tagName, 'H2');
    assert.equal(h.notice.className, 'lsdrc-wui-di-alert lsdrc-wui-di-warning');
    assert.equal(h.resume.className, 'lsdrc-wui-di-primary-button');
    assert.equal(h.discard.className, 'lsdrc-wui-button lsdrc-wui-button--secondary lsdrc-wui-di-secondary-button');
    assert.match(h.notice.textContent, /Your import of Business & <Directory> is paused/);
    assert.match(h.notice.textContent, /Your imported content will be kept/);
    assert.equal(h.notice.hidden, false);
    h.resume.click();
    assert.equal(h.notice.hidden, true);
    assert.equal(h.notice.style.display, 'none');
    assert.equal(h.discard.style.display, 'none');
    assert.equal(content.contains(h.resume), true, 'Running and recovery controls remain available with the log');
    h.timers.shift().callback();
    assert.equal(h.notice.hidden, true);
    assert.equal(h.resume.disabled, false);
    assert.notEqual(h.discard.style.display, 'none');
    assert.match(content.querySelector('.js-lsdrc-wui-di-content-log').textContent, /Connection lost/);
    assert.equal(content.querySelectorAll('[role="alert"]').length, 0, 'Errors stay in the log instead of the footer');
    assert.equal(content.querySelector('.lsdrc-wui-di__footer-actions').contains(h.resume), true);
    h.w.document.querySelector('.js-lsdrc-wui-di-step-nav').click();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(h.notice.hidden, false);
    assert.equal(h.notice.contains(h.resume), true);
    assert.match(h.notice.querySelector('[role="alert"]').textContent, /Connection lost/);
    h.close();
});

test('a canceled or failed discard keeps an uncertain import visible with Resume disabled', async () => {
    const h = harness([{httpError: {error: 'Could not discard', pending: true}}], progress(20, {resumable: false}));
    const notice = h.notice;
    const [resume, discard] = notice.querySelectorAll('button');
    discard.click();
    h.w.document.querySelector('[data-wui-confirm-cancel]').click();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(resume.disabled, true);
    assert.equal(h.requests.length, 1);
    discard.click();
    h.w.document.querySelector('[data-wui-confirm-accept]').click();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(notice.hidden, false);
    assert.match(notice.textContent, /Could not discard/);
    assert.equal(resume.disabled, true);
    assert.equal(discard.disabled, false);
    discard.click();
    h.w.document.querySelector('[data-wui-confirm-accept]').click();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(h.requests.at(-1).data.session, 'saved');
    assert.equal(notice.hidden, true);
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

test('each log row uses its batch counts, while overall progress remains cumulative', () => {
    const first = progress(20, {
        counts: {successful: 19, skipped: 1, failed: 0},
        batch: {stage: 'content', counts: {successful: 19, skipped: 1, failed: 0}, warnings: ['Record 3 skipped (award.svg).']}
    });
    const next = progress(40, {stage: 'widgets', counts: {successful: 39, skipped: 1, failed: 0}});
    const done = progress(40, {status: 'completed', pending: false, batch: null, title: 'Import completed with warnings'});
    const h = harness([first, next, done]);
    h.adapter.request({data: {action: 'import_demo_data', selected: 0}});
    h.timers.shift().callback();
    assert.match(h.w.document.querySelector('[role="status"]').textContent, /widgets: 40\/41 processed; 39 successful, 1 skipped/);
    h.timers.shift().callback();
    const log = h.w.document.querySelector('.js-wui-di-content-log');
    assert.deepEqual(Array.from(log.children, item => item.textContent), [
        'content batch: 19 successful, 1 skipped, 0 failed.',
        'Record 3 skipped (award.svg).',
        'content batch: 20 successful, 0 skipped, 0 failed.'
    ]);
    h.close();
});

test('real shared UI completes through the batch adapter', () => {
    const complete = progress(41, {status: 'completed', pending: false, error: '', title: 'Done', message: 'All imported'});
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
    test(`${product} discard confirmation can be canceled and hides the notice only after success`, async () => {
        const h = harness([], progress(20), true, product);
        const notice = h.notice;
        const [resume, discard] = notice.querySelectorAll('button');
        discard.click();
        const dialog = h.w.document.querySelector('[role="alertdialog"]');
        assert.match(dialog.textContent, /Business & <Directory>/);
        assert.match(dialog.textContent, /Previously imported content will be kept/);
        assert.equal(h.requests.length, 1);
        h.w.document.querySelector(`[data-${product}-wui-confirm-cancel]`).click();
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(notice.hidden, false);
        assert.equal(h.requests.length, 1);
        assert.equal(resume.disabled, false);
        assert.equal(discard.disabled, false);
        discard.click();
        h.w.document.querySelector(`[data-${product}-wui-confirm-accept]`).click();
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(h.requests.at(-1).data.action, 'webilia_wp_demo_discard_import');
        assert.equal(notice.hidden, true);
        assert.equal(h.w.document.querySelector('[role="alertdialog"]'), null);
        h.close();
    });

    test(`${product} scoped importer advances from setup and completes without a native form submission`, () => {
        const authWarning = 'The demo authentication settings were skipped.';
        const batchWarning = 'Record 3 skipped (award.svg).';
        const first = progress(20, {
            counts: {successful: 19, skipped: 1, failed: 0},
            batch: {stage: 'content', counts: {successful: 19, skipped: 1, failed: 0}, warnings: [batchWarning]}
        });
        const complete = progress(41, {
            status: 'completed', pending: false, error: '', stage: 'finalize', batch: null,
            counts: {successful: 40, skipped: 1, failed: 0}, warning_count: 1, listdom_auth_warning: authWarning,
            title: 'Import completed with warnings', message: 'Import totals: 40 successful, 1 skipped, 0 failed. ' + authWarning
        });
        const h = harness([first, complete], {pending: false}, true, product);
        const event = h.$.Event('submit');
        h.$('form').trigger(event);
        assert.equal(event.isDefaultPrevented(), true);
        h.w.document.querySelector(`.js-${product}-wui-di-setup-continue`).click();
        assert.equal(h.requests.length, 2);
        assert.equal(h.resume.hidden, true);
        assert.equal(h.resume.style.display, 'none');
        assert.equal(h.resume.parentElement.hidden, true);
        h.timers.shift().callback();
        assert.equal(h.w.document.querySelector(`.js-${product}-wui-di-page`).dataset.pageState, 'done');
        assert.match(h.w.document.querySelector('[role="status"]').textContent, /41\/41.*40 successful, 1 skipped, 0 failed/);
        const log = h.w.document.querySelector(`.js-${product}-wui-di-content-log`);
        assert.match(log.textContent, /Record 3 skipped/);
        assert.equal(log.querySelector('.is-error'), null);
        assert.equal(h.w.document.querySelector(`.js-${product}-wui-di-done-title`).textContent, complete.title);
        assert.equal(h.w.document.querySelector(`.js-${product}-wui-di-done-message`).textContent, complete.message);
        assert.equal(h.resume.hidden, true);
        h.close();
    });

    test(`${product} scoped recovery blocks a fresh import and resumes the saved session`, () => {
        const complete = progress(41, {status: 'completed', pending: false, error: '', title: 'Done', message: 'Resumed'});
        const h = harness([complete], progress(20), true, product);
        const event = new h.w.Event('submit', {bubbles: true, cancelable: true});
        h.w.document.querySelector('form').dispatchEvent(event);
        assert.equal(event.defaultPrevented, true);
        h.resume.click();
        assert.equal(h.requests.at(-1).data.session, 'saved');
        assert.equal(h.w.document.querySelector(`.js-${product}-wui-di-done-message`).textContent, 'Resumed');
        assert.equal(h.w.document.querySelector(`.${product}-wui-di__timeline-item`).classList.contains('is-done'), true);
        h.close();
    });
}

for (const stage of ['prepare', 'content', 'widgets', 'settings', 'customizer', 'finalize']) {
    test(`Resume restores the content step and saved ${stage} progress without an Importing button`, () => {
        const complete = progress(41, {status: 'completed', pending: false, title: 'Done', message: 'Imported'});
        const h = harness([progress(40, {stage}), {httpError: {error: 'Connection lost'}}, complete], progress(20, {stage}), true, 'lsdrc');
        const notice = h.notice;
        const [resume, discard] = notice.querySelectorAll('button');
        const log = h.w.document.querySelector('.js-lsdrc-wui-di-content-log');
        const entry = h.w.document.createElement('li');
        entry.textContent = 'Previous import log';
        log.prepend(entry);
        assert.equal(notice.querySelector('strong').textContent, 'Your import of Business & <Directory> is paused.');
        assert.equal(notice.querySelector('directory'), null, 'Demo names are rendered as text');
        resume.click();
        assert.equal(h.w.document.querySelector('.js-lsdrc-wui-di-page').dataset.pageState, 'content');
        assert.equal(h.w.document.querySelector('[data-step="content"]').style.display, 'flex');
        assert.equal(notice.hidden, true);
        assert.equal(resume.textContent, 'Resume');
        assert.equal(resume.hidden, true);
        assert.equal(resume.style.display, 'none');
        assert.equal(resume.disabled, true);
        const requestCount = h.requests.length;
        resume.click();
        assert.equal(h.requests.length, requestCount, 'Importing cannot start another request loop');
        assert.equal(discard.hidden, true);
        assert.equal(notice.getAttribute('aria-busy'), 'true');
        assert.equal(log.firstChild, entry, 'Resuming preserves existing logs');
        assert.match(log.textContent, /content batch: 20 successful/);
        h.timers.shift().callback();
        assert.equal(resume.textContent, 'Resume');
        assert.equal(resume.disabled, false);
        assert.equal(resume.hidden, false);
        assert.notEqual(resume.style.display, 'none');
        assert.equal(discard.hidden, false);
        assert.match(log.textContent, /Connection lost/);
        assert.equal(notice.querySelector('strong').textContent, 'Your import of Business & <Directory> is paused.', 'Network failures retain the saved demo');
        resume.click();
        assert.equal(h.requests.at(-1).data.session, 'saved');
        assert.equal(h.w.document.querySelector('.js-lsdrc-wui-di-page').dataset.pageState, 'done');
        assert.equal(resume.hidden, true);
        h.close();
    });
}
