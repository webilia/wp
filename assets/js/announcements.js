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
    const navigationStart = performance.timeOrigin || Date.now() - performance.now();
    const elapsed = () => Math.max(performance.now(), Date.now() - navigationStart);
    const badgeDeadlines = (snapshot, start) => (snapshot.private_active_remaining_ms || [])
      .filter(value => Number.isFinite(value) && value > 0).map(value => start + value);
    let latest = config;
    let privateBadge = badgeDeadlines(config, 0);
    let generation = 0;
    let pending = Promise.resolve();
    let cachedRead = false;
    let expiryTimer;
    let opened = false;
    let ui;

    const visible = () => {
      const now = elapsed();
      return { ...latest, items: latest.items.filter(item => !isPrivate(item) || item.deadline > now) };
    };
    const reconcileCards = () => {
      const authorized = new Map(visible().items.filter(isPrivate).map(item => [item.id, item.state]));
      let publicCount = 0;
      for (const list of modal.querySelectorAll('[data-wui-announcement-list]')) {
        const state = list.dataset.wuiAnnouncementList;
        for (const card of list.querySelectorAll('[data-wui-announcement-id]')) {
          const id = card.dataset.wuiAnnouncementId;
          if (id.startsWith(prefix)) {
            if (authorized.get(id) !== state) card.remove();
          } else if (state === 'active') {
            publicCount++;
          }
        }
        if (!list.children.length) {
          const empty = document.createElement('p');
          empty.dataset.wuiAnnouncementEmpty = '';
          empty.textContent = config.labels['empty_' + list.dataset.wuiAnnouncementList] || 'No announcements.';
          list.append(empty);
        }
      }
      const count = publicCount + privateBadge.filter(deadline => deadline > elapsed()).length
        + [...authorized.values()].filter(state => state === 'active').length;
      if (typeof WebiliaUI.announcements.updateCount === 'function') {
        WebiliaUI.announcements.updateCount(modal, count);
        return;
      }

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
      const now = elapsed();
      privateBadge = privateBadge.filter(deadline => deadline > now);
      const deadlines = [...privateBadge, ...visible().items.filter(isPrivate).map(item => item.deadline)];
      if (deadlines.length) {
        expiryTimer = setTimeout(() => {
          latest = visible();
          reconcileCards();
          scheduleExpiry();
        }, Math.max(1, Math.ceil(Math.min(...deadlines) - now)));
      }
    };

    const discardPrivate = () => {
      generation++;
      privateBadge = [];
      latest = { ...latest, items: latest.items.filter(item => !isPrivate(item)) };
      reconcileCards();
      scheduleExpiry();
    };

    const request = (action, id = '', countOnly = false) => {
      const ticket = generation;
      // Serialize this inbox's reads and dismissals so overlapping actions
      // cannot replace a newer authorization with an older response.
      const queued = pending.then(async () => {
        if (ticket !== generation) return false;
        const started = elapsed();
        try {
          const body = new URLSearchParams({ action, consumer: config.consumer, nonce: config.nonce, id });
          if (countOnly) body.set('private_count_only', '1');
          const response = await fetch(config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body });
          const result = await response.json();
          if (ticket !== generation) return false;
          if (!Array.isArray(result.data?.items)) throw new Error(config.labels.error);
          privateBadge = badgeDeadlines(result.data, started);
          latest = { ...result.data, items: result.data.items.map(item => isPrivate(item)
            ? { ...item, deadline: started + Number(item.remaining_ms) } : item) };
          latest = visible();
          reconcileCards();
          scheduleExpiry();
          return response.ok && result.success;
        } catch (error) {
          if (ticket === generation) discardPrivate();
          throw error;
        }
      });
      pending = queued.catch(() => {});
      return queued;
    };

    const repaint = () => {
      cachedRead = true;
      try {
        return ui.refresh();
      } finally {
        cachedRead = false;
      }
    };

    ui = WebiliaUI.announcements.init(modal, {
      ...config,
      items: undefined,
      load: async () => {
        if (!cachedRead && !await request('webilia_announcements_read')) throw new Error(config.labels.error);
        return visible();
      },
      dismiss: async (id, collapse) => {
        const ok = await request('webilia_announcements_dismiss', id);
        if (ok && !id.startsWith(prefix) && collapse) await collapse();
        // The UI also maintains public dismissal state. Repaint from the server
        // before its dismissal callback runs, including on a rejected action.
        await repaint();
        if (!ok) throw new Error(config.labels.error);
      },
    });
    // Guard all paints, including shared UI versions that repaint from their
    // internal list without calling the adapter first.
    const observer = new MutationObserver(reconcileCards);
    for (const list of modal.querySelectorAll('[data-wui-announcement-list]')) {
      observer.observe(list, { childList: true });
    }
    reconcileCards();
    scheduleExpiry();
    modal.addEventListener('wui:modal:opened', () => { opened = true; });
    modal.addEventListener('wui:modal:closed', () => { opened = false; });
    const checkConnection = () => {
      discardPrivate();
      if (!document.hidden) refreshConnection();
    };
    const refreshConnection = () => {
      request('webilia_announcements_read', '', !opened).then(ok => {
        if (ok && opened) return repaint();
      }).catch(() => {});
    };
    const connectionKey = 'webilia-announcements-connection:' + config.scope + ':' + config.consumer;
    const publishConnectionChange = () => {
      try { localStorage.setItem(connectionKey, String(Date.now())); } catch (error) { /* Storage can be disabled. */ }
    };
    document.addEventListener('webilia:connection:changed', () => {
      discardPrivate();
      publishConnectionChange();
      if (!document.hidden) refreshConnection();
    });
    window.addEventListener('storage', event => { if (event.key === connectionKey) checkConnection(); });
    if (config.connectionChanged) publishConnectionChange();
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
        dismiss: async (id, collapse) => {
          await request('webilia_announcements_dismiss', id);
          if (collapse) await collapse();
        },
      });
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true });
  else init();
})();
