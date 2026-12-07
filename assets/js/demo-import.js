(function ($) {
    'use strict';
    const config = window.webiliaWPImportConfig || {className: 'wui', ui: 'WebiliaUI', labels: 'webiliaWPImportLabels'};
    const selector = value => value.replace(/\bwui\b/g, config.className);
    const root = document.querySelector(selector('.js-wui-di-page'));
    if (!root || root.dataset.wpBatchesInitialized) return;
    root.dataset.wpBatchesInitialized = 'true';
    const labels = window[config.labels] || {};
    let session = '';
    let pending = false;
    let running = false;
    let checking = true;
    let saved = {};
    let lastError = '';
    const panel = document.createElement('div');
    panel.className = selector('wui-di-alert wui-di-warning');
    panel.hidden = true;
    const demo = document.createElement('p');
    const demoName = document.createElement('strong');
    demo.append(demoName);
    const help = document.createElement('p');
    const progress = document.createElement('p');
    progress.setAttribute('role', 'status');
    progress.setAttribute('aria-live', 'polite');
    const error = document.createElement('p');
    error.setAttribute('role', 'alert');
    const resume = document.createElement('button');
    resume.type = 'button';
    resume.className = selector('wui-di-primary-button');
    resume.textContent = labels.resume;
    resume.hidden = true;
    const discard = document.createElement('button');
    discard.type = 'button';
    discard.className = selector('wui-button wui-button--secondary wui-di-secondary-button');
    discard.textContent = labels.discard;
    discard.hidden = true;
    const recovery = document.createElement('div');
    recovery.className = selector('wui-di__footer-actions');
    recovery.append(resume, discard);
    panel.append(demo, help, progress, error, recovery);
    const selectStep = root.querySelector(selector('.js-wui-di-step-panel[data-step="select"]'));
    const heading = selectStep && selectStep.querySelector(selector('.wui-di-admin-section-heading'));
    (heading || selectStep || root).prepend(panel);
    $(root).find(selector('.js-wui-di-content-restart')).remove();

    function updateView() {
        const step = root.dataset.pageState || 'select';
        panel.hidden = !pending || step !== 'select';
        $(panel).toggle(!panel.hidden);
        recovery.hidden = !pending || running;
        $(recovery).toggle(!recovery.hidden);
        if (step === 'content') {
            const content = root.querySelector(selector('.js-wui-di-step-panel[data-step="content"]'));
            const footer = content && content.querySelector(selector('.wui-di__footer-actions'));
            const target = footer || content;
            if (target && recovery.parentElement !== target) target.append(recovery);
        } else if (recovery.parentElement !== panel) panel.append(recovery);
    }
    new MutationObserver(updateView).observe(root, {attributes: true, attributeFilter: ['data-page-state']});
    updateView();

    function render(data) {
        const batch = data.batch;
        saved = Object.assign({}, saved, data);
        data = saved;
        if (typeof data.pending === 'boolean') pending = data.pending;
        if (data.session) session = data.session;
        demo.hidden = !data.demo;
        demoName.textContent = (labels.paused_demo || labels.demo || '%s').replace('%s', () => data.demo || '');
        help.textContent = data.resumable === false ? labels.resume_unavailable : labels.resume_help;
        if (data.counts) {
            const stage = labels['batch_stage_' + data.stage] || data.stage;
            const values = [stage, data.processed, data.total, data.counts.successful, data.counts.skipped, data.counts.failed];
            progress.textContent = (labels.progress || '').replace(/%([1-6])\$[sd]/g, (_, n) => String(values[n - 1]));
        } else progress.textContent = data.resumable === false ? '' : labels.pending || '';
        error.textContent = data.error || '';
        resume.hidden = !pending || running;
        discard.hidden = !pending || running;
        $(resume).toggle(!resume.hidden);
        $(discard).toggle(!discard.hidden);
        resume.disabled = running || data.resumable === false;
        panel.setAttribute('aria-busy', String(running));
        updateView();
        $(root).find(selector('.js-wui-di-content-stage-label')).text(progress.textContent);
        $(root).find(selector('.js-wui-di-content-context')).text(data.demo || '');
        if (root.dataset.pageState === 'content') {
            $(root).find(selector('.wui-di__timeline-item[data-step="content"]'))
                .toggleClass('is-processing', running).toggleClass('is-error', !!data.error);
        }
        if (batch && batch.counts) {
            const stage = labels['batch_stage_' + batch.stage] || batch.stage;
            const values = [stage, batch.counts.successful, batch.counts.skipped, batch.counts.failed];
            const message = (labels.batch_progress || '').replace(/%([1-4])\$[sd]/g, (_, n) => String(values[n - 1]));
            appendLog(message, batch.counts.failed > 0);
            (batch.warnings || []).forEach(warning => appendLog(warning));
        }
        if (data.error && data.error !== lastError) appendLog(data.error, true);
        lastError = data.error || '';
        // The shared UI's restart starts its plugin queue again; recovery uses the saved session instead.
    }

    function appendLog(message, failed = false) {
        const entry = document.createElement('li');
        entry.className = selector('wui-di__stage-log-item') + (failed ? ' is-error' : ' is-info');
        entry.textContent = message;
        $(root).find(selector('.js-wui-di-content-log')).append(entry);
    }

    function send(data, config = {}) {
        return $.ajax(Object.assign({}, config, {
            method: 'POST', url: root.dataset.ajaxUrl, dataType: 'json',
            data: Object.assign({}, data, {security: root.dataset.ajaxNonce, action: 'webilia_wp_demo_' + data.action})
        }));
    }

    function failure(xhr) {
        const data = xhr && xhr.responseJSON || {};
        running = false;
        render(Object.assign({pending: true}, data, {error: data.error || labels.error_connection}));
    }

    /** Keep the shared controller's promise pending while this adapter processes its batches. */
    function run(config = {}) {
        const deferred = $.Deferred();
        running = true;
        pending = true;
        render({pending: true, error: ''});
        function next() {
            const data = Object.assign({}, config.data || {}, {action: 'import_demo_data'});
            if (session) data.session = session;
            send(data, config).done(response => {
                const valid = response && ['newAJAX', 'afterAllImportAJAX', 'completed'].includes(response.status);
                if (!valid || response.error) {
                    const xhr = {responseJSON: response || {}, responseText: JSON.stringify(response || {})};
                    failure(xhr);
                    deferred.reject(xhr);
                    return;
                }
                if (response.status !== 'completed') {
                    render(response);
                    window.setTimeout(next, 500);
                    return;
                }
                running = false;
                pending = false;
                render(response);
                session = '';
                // The shared UI treats the presence of an error field as failure.
                const completion = {...response};
                delete completion.error;
                deferred.resolve(completion);
            }).fail(xhr => { failure(xhr); deferred.reject(xhr); });
        }
        next();
        return deferred.promise();
    }

    function showStep(step) {
        $(root).find(selector('.js-wui-di-step-panel')).hide().removeClass('is-active is-entering');
        $(root).find(selector('.js-wui-di-step-panel[data-step="' + step + '"]')).css('display', 'flex').addClass('is-active');
        root.dataset.pageState = step;
        updateView();
    }

    function showCompleted(response) {
        showStep('done');
        $(root).find(selector('.js-wui-di-done-title')).text(response.title);
        $(root).find(selector('.js-wui-di-done-message')).text(response.message);
        $(root).find(selector('.wui-di__timeline-item')).removeClass('is-active is-error is-disabled is-processing').addClass('is-done');
    }

    resume.addEventListener('click', () => {
        if (running) return;
        // All saved record stages run in the content step, after the plugin queue finishes.
        showStep('content');
        $(root).find(selector('.wui-di__timeline-item')).removeClass('is-active is-error is-disabled is-processing');
        $(root).find(selector('.wui-di__timeline-item[data-step="select"], .wui-di__timeline-item[data-step="setup"], .wui-di__timeline-item[data-step="plugins"]')).addClass('is-done');
        $(root).find(selector('.wui-di__timeline-item[data-step="content"]')).addClass('is-active');
        $(root).find(selector('.wui-di__timeline-item[data-step="done"]')).addClass('is-disabled');
        run().done(showCompleted);
    });
    discard.addEventListener('click', async () => {
        if (running || discard.disabled) return;
        resume.disabled = discard.disabled = true;
        const name = saved.demo ? (labels.demo || '%s').replace('%s', () => saved.demo) : '';
        const message = [name, labels.discard_confirm].filter(Boolean).join(' ');
        const modal = window[config.ui].modal;
        const confirmed = modal && typeof modal.confirm === 'function'
            ? await modal.confirm({title: labels.discard_title, message, confirmLabel: labels.discard,
                cancelLabel: labels.cancel, closeLabel: labels.close, danger: true})
            : window.confirm(message);
        if (!confirmed) {
            render({});
            discard.disabled = false;
            return;
        }
        send({action: 'discard_import', session}).done(response => {
            pending = false;
            session = '';
            saved = {};
            lastError = '';
            render(response);
            panel.hidden = true;
            $(root).find(selector('.js-wui-di-import-button, .js-wui-di-setup-back, .js-wui-di-setup-continue')).prop('disabled', false);
        }).fail(failure).always(() => { resume.disabled = saved.resumable === false; discard.disabled = false; });
    });
    root.addEventListener('submit', event => {
        if ((pending || running || checking) && event.target.matches(selector('.js-wui-di-import-form'))) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);
    root.addEventListener('click', event => {
        if (((pending || checking) && event.target.closest(selector('.js-wui-di-setup-continue, .js-wui-di-content-restart')))
            || (running && event.target.closest(selector('.js-wui-di-step-nav, .js-wui-di-setup-back')))) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);

    window[config.ui].demoImport.init(root, {
        jquery: $, labels,
        request(config) {
            if (config.data.action === 'install_plugin') return send(config.data, config);
            return run(config);
        }
    });
    send({action: 'import_status'}).done(data => {
        if (data.pending) render(data);
    }).fail(xhr => {
        failure(xhr);
    }).always(() => { checking = false; });
})(jQuery);
