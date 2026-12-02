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
    const panel = document.createElement('div');
    panel.className = 'notice notice-info';
    panel.hidden = true;
    const progress = document.createElement('p');
    progress.setAttribute('role', 'status');
    progress.setAttribute('aria-live', 'polite');
    const error = document.createElement('p');
    error.setAttribute('role', 'alert');
    const resume = document.createElement('button');
    resume.type = 'button';
    resume.className = 'button button-primary';
    resume.textContent = labels.resume;
    resume.hidden = true;
    const discard = document.createElement('button');
    discard.type = 'button';
    discard.className = 'button';
    discard.textContent = labels.discard;
    discard.hidden = true;
    panel.append(progress, error, resume, document.createTextNode(' '), discard);
    root.prepend(panel);
    $(root).find(selector('.js-wui-di-content-restart')).remove();

    function render(data) {
        if (typeof data.pending === 'boolean') pending = data.pending;
        if (data.session) session = data.session;
        panel.hidden = false;
        if (data.counts) {
            const stage = labels['batch_stage_' + data.stage] || data.stage;
            const values = [stage, data.processed, data.total, data.counts.successful, data.counts.skipped, data.counts.failed];
            progress.textContent = (labels.progress || '').replace(/%([1-6])\$[sd]/g, (_, n) => String(values[n - 1]));
        } else progress.textContent = labels.pending || '';
        error.textContent = data.error || '';
        resume.hidden = discard.hidden = !pending || running;
        resume.disabled = data.resumable === false;
        panel.setAttribute('aria-busy', String(running));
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
        resume.hidden = discard.hidden = true;
        panel.setAttribute('aria-busy', 'true');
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

    function showCompleted(response) {
        $(root).find(selector('.js-wui-di-step-panel')).hide().removeClass('is-active is-entering');
        $(root).find(selector('.js-wui-di-step-panel[data-step="done"]')).css('display', 'flex').addClass('is-active');
        $(root).find(selector('.js-wui-di-done-title')).text(response.title);
        $(root).find(selector('.js-wui-di-done-message')).text(response.message);
        $(root).find(selector('.wui-di__timeline-item')).removeClass('is-active is-error is-disabled is-processing').addClass('is-done');
        root.dataset.pageState = 'done';
    }

    resume.addEventListener('click', () => { if (!running) run().done(showCompleted); });
    discard.addEventListener('click', () => {
        if (running) return;
        resume.disabled = discard.disabled = true;
        send({action: 'discard_import', session}).done(response => {
            pending = false;
            session = '';
            render(response);
            progress.textContent = labels.discarded;
            $(root).find(selector('.js-wui-di-import-button, .js-wui-di-setup-back, .js-wui-di-setup-continue')).prop('disabled', false);
        }).fail(failure).always(() => { resume.disabled = discard.disabled = false; });
    });
    root.addEventListener('submit', event => {
        if ((pending || running || checking) && event.target.matches(selector('.js-wui-di-import-form'))) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);
    root.addEventListener('click', event => {
        if ((pending || checking) && event.target.closest(selector('.js-wui-di-setup-continue, .js-wui-di-content-restart'))) {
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
