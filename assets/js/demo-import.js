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
    let lastLog = '';
    const panel = document.createElement('div');
    panel.className = selector('wui-di-alert wui-di-warning wui-sp-alert wui-sp-info');
    panel.hidden = true;
    const demo = document.createElement('p');
    const demoName = document.createElement('strong');
    demo.append(demoName);
    const help = document.createElement('p');
    help.textContent = labels.resume_help;
    const progress = document.createElement('p');
    progress.setAttribute('role', 'status');
    progress.setAttribute('aria-live', 'polite');
    const error = document.createElement('p');
    error.setAttribute('role', 'alert');
    const resume = document.createElement('button');
    resume.type = 'button';
    resume.className = 'button button-primary';
    const resumeText = document.createElement('span');
    const spinner = document.createElement('span');
    spinner.className = 'spinner is-active';
    spinner.setAttribute('aria-hidden', 'true');
    resume.append(resumeText, spinner);
    resume.hidden = true;
    const discard = document.createElement('button');
    discard.type = 'button';
    discard.className = 'button';
    discard.textContent = labels.discard;
    discard.hidden = true;
    const recovery = document.createElement('div');
    recovery.append(error, resume, document.createTextNode(' '), discard);
    panel.append(demo, help, progress, recovery);
    const noticeRoot = document.createElement('div');
    noticeRoot.className = selector('wui wui-sp-root');
    noticeRoot.append(panel);
    const selectStep = root.querySelector(selector('.js-wui-di-step-panel[data-step="select"]'));
    const heading = selectStep && selectStep.querySelector(selector('.wui-di-admin-section-heading'));
    (heading || selectStep || root).prepend(noticeRoot);
    $(root).find(selector('.js-wui-di-content-restart')).remove();

    function updateView() {
        const step = root.dataset.pageState || 'select';
        panel.hidden = !pending || step !== 'select';
        noticeRoot.hidden = panel.hidden;
        $(panel).toggle(!panel.hidden);
        recovery.hidden = !pending;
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
        saved = Object.assign({}, saved, data);
        data = saved;
        if (typeof data.pending === 'boolean') pending = data.pending;
        if (data.session) session = data.session;
        demo.hidden = !data.demo;
        demoName.textContent = (labels.paused_demo || labels.demo || '%s').replace('%s', () => data.demo || '');
        if (data.counts) {
            const stage = labels['batch_stage_' + data.stage] || data.stage;
            const values = [stage, data.processed, data.total, data.counts.successful, data.counts.skipped, data.counts.failed];
            progress.textContent = (labels.progress || '').replace(/%([1-6])\$[sd]/g, (_, n) => String(values[n - 1]));
        } else progress.textContent = labels.pending || '';
        error.textContent = data.error || '';
        resume.hidden = !pending;
        discard.hidden = !pending || running;
        resume.disabled = running || data.resumable === false;
        resumeText.textContent = running ? labels.importing : labels.resume;
        $(spinner).toggle(running);
        panel.setAttribute('aria-busy', String(running));
        updateView();
        $(root).find(selector('.js-wui-di-content-stage-label')).text(progress.textContent);
        $(root).find(selector('.js-wui-di-content-context')).text(data.demo || '');
        if (root.dataset.pageState === 'content') {
            $(root).find(selector('.wui-di__timeline-item[data-step="content"]'))
                .toggleClass('is-processing', running).toggleClass('is-error', !!data.error);
        }
        const message = [data.counts ? progress.textContent : '', data.error].filter(Boolean).join(' ');
        if (message && message !== lastLog) {
            const entry = document.createElement('li');
            entry.className = selector('wui-di__stage-log-item') + (data.error ? ' is-error' : ' is-info');
            entry.textContent = message;
            $(root).find(selector('.js-wui-di-content-log')).append(entry);
            lastLog = message;
        }
        // The shared UI's restart starts its plugin queue again; recovery uses the saved session instead.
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
                render(response);
                if (response.status !== 'completed') {
                    window.setTimeout(next, 500);
                    return;
                }
                running = false;
                pending = false;
                render(response);
                session = '';
                deferred.resolve(response);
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
            lastLog = '';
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
