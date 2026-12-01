(function () {
  const publicInbox = !window.WebiliaWPAnnouncements;
  const privateInbox = !window.WebiliaWPAnnouncementsPrivate;
  if (!publicInbox && !privateInbox) return;
  window.WebiliaWPAnnouncements = true;
  window.WebiliaWPAnnouncementsPrivate = true;

  function initPrivate(wrapper) {
    const config = JSON.parse(wrapper.dataset.webiliaPrivateAnnouncements);
    const modal = wrapper.querySelector('[data-wui-modal]');
    const prefix = 'private:' + config.consumer + ':';
    const isPrivate = item => item.id.startsWith(prefix);
    let latest = config;
    let generation = 0;
    let cachedRead = false;
    let expiryTimer;
    let opened = false;
    let ui;

    const visible = () => ({ ...latest, items: latest.items.filter(item => !isPrivate(item) || item.deadline > performance.now()) });
    const reconcileCards = () => {
      const authorized = new Set(visible().items.map(item => item.id));
      for (const list of modal.querySelectorAll('[data-wui-announcement-list]')) {
        for (const card of list.querySelectorAll('[data-wui-announcement-id]')) {
          const id = card.dataset.wuiAnnouncementId;
          if (id.startsWith(prefix) && !authorized.has(id)) card.remove();
        }
        if (!list.children.length) {
          const empty = document.createElement('p');
          empty.textContent = config.labels['empty_' + list.dataset.wuiAnnouncementList] || 'No announcements.';
          list.append(empty);
        }
      }
      const count = modal.querySelectorAll('[data-wui-announcement-list="active"] [data-wui-announcement-id]').length;
      for (const button of document.querySelectorAll('[data-wui-modal-open]')) {
        if (button.dataset.wuiModalOpen !== modal.id) continue;
        const badge = button.querySelector('[data-wui-announcement-count]');
        if (badge) {
          badge.textContent = String(count);
          badge.hidden = count === 0;
        }
        if (button.dataset.wuiCountLabel) button.setAttribute('aria-label', button.dataset.wuiCountLabel.replace('{count}', String(count)));
      }
    };

    const scheduleExpiry = () => {
      clearTimeout(expiryTimer);
      const deadlines = visible().items.filter(isPrivate).map(item => item.deadline);
      if (deadlines.length) {
        expiryTimer = setTimeout(() => {
          latest = visible();
          reconcileCards();
          scheduleExpiry();
        }, Math.max(1, Math.ceil(Math.min(...deadlines) - performance.now())));
      }
    };

    const discardPrivate = () => {
      generation++;
      latest = { ...latest, items: latest.items.filter(item => !isPrivate(item)) };
      reconcileCards();
      scheduleExpiry();
    };

    const request = async (action, id = '') => {
      const ticket = ++generation;
      const started = performance.now();
      let result;
      try {
        const response = await fetch(config.ajaxUrl, { method: 'POST', credentials: 'same-origin',
          body: new URLSearchParams({ action, consumer: config.consumer, nonce: config.nonce, id }) });
        result = await response.json();
        if (!Array.isArray(result.data?.items)) throw new Error(config.labels.error);
        if (ticket === generation) {
          latest = { ...result.data, items: result.data.items.map(item => isPrivate(item)
            ? { ...item, deadline: started + item.remaining_ms } : item) };
          latest = visible();
          reconcileCards();
          scheduleExpiry();
        }
        return response.ok && result.success;
      } catch (error) {
        if (ticket === generation) discardPrivate();
        throw error;
      }
    };

    ui = WebiliaUI.announcements.init(modal, {
      ...config,
      items: undefined,
      load: async () => {
        if (!cachedRead && !await request('webilia_announcements_read')) throw new Error(config.labels.error);
        return visible();
      },
      dismiss: async id => {
        const ok = await request('webilia_announcements_dismiss', id);
        // The UI also maintains public dismissal state. Repaint from the server
        // before its dismissal callback runs, including on a rejected action.
        cachedRead = true;
        const repaint = ui.refresh();
        cachedRead = false;
        await repaint;
        if (!ok) throw new Error(config.labels.error);
      },
    });
    if (config.private_badge_ms !== null) {
      setTimeout(reconcileCards, Math.max(0, config.private_badge_ms - performance.now()));
    }

    // A concurrent public dismissal can repaint its own copy of the list.
    document.addEventListener('wui:announcement:dismissed', reconcileCards);
    modal.addEventListener('wui:modal:opened', () => { opened = true; });
    modal.addEventListener('wui:modal:closed', () => { opened = false; });
    const checkConnection = () => {
      if (document.hidden) return;
      discardPrivate();
      if (opened) ui.refresh();
    };
    document.addEventListener('visibilitychange', checkConnection);
    window.addEventListener('pageshow', event => { if (event.persisted) checkConnection(); });
  }

  function init() {
    if (privateInbox) document.querySelectorAll('[data-webilia-private-announcements]').forEach(initPrivate);
    if (publicInbox) document.querySelectorAll('[data-webilia-announcements]').forEach(wrapper => {
      const config = JSON.parse(wrapper.dataset.webiliaAnnouncements);
      const request = async (action, id = '') => {
        const response = await fetch(config.ajaxUrl, { method: 'POST', credentials: 'same-origin',
          body: new URLSearchParams({ action, consumer: config.consumer, nonce: config.nonce, id }) });
        const result = await response.json();
        if (!response.ok || !result.success) throw new Error(config.labels.error);
        return result.data;
      };
      WebiliaUI.announcements.init(wrapper.querySelector('[data-wui-modal]'), {
        ...config, load: () => request('webilia_announcements_read'),
        dismiss: id => request('webilia_announcements_dismiss', id),
      });
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true });
  else init();
})();
