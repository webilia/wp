import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { JSDOM } from 'jsdom';

const source = await readFile(new URL('../../assets/js/announcements.js', import.meta.url), 'utf8');
const tick = () => new Promise(resolve => setImmediate(resolve));
const item = (id, remaining_ms, state = 'active') => ({ id, remaining_ms, state });
const notice = (id, duration, state) => item('private:daytidy:' + id, duration, state);

function inbox({ badge = [], legacyLoaded = false } = {}) {
  const dom = new JSDOM(
    '<button data-wui-modal-open="inbox" data-wui-count-label="{count} new notices"><span data-wui-announcement-count></span></button>'
    + '<div data-webilia-private-announcements><section data-wui-modal id="inbox">'
    + '<div data-wui-announcement-list="active"><article data-wui-announcement-id="remote:news"></article></div>'
    + '<div data-wui-announcement-list="dismissed"><p>Nothing dismissed</p></div></section></div>',
    { url: 'https://site.test/wp-admin/admin.php?page=daytidy', runScripts: 'outside-only' }
  );
  const w = dom.window;
  const d = w.document;
  let now = 0;
  let hidden = false;
  let nextTimer = 0;
  const timers = new Map();
  const requests = [];
  const publicItem = item('remote:news');
  const localItem = item('local:consumer:daytidy:note');
  const modal = d.querySelector('[data-wui-modal]');
  let options;
  let busy = false;
  let internalItems = [publicItem];

  Object.defineProperty(w.performance, 'timeOrigin', { value: 1000000 });
  Object.defineProperty(w.performance, 'now', { value: () => now });
  w.Date.now = () => 1000000 + now;
  Object.defineProperty(d, 'hidden', { get: () => hidden });
  w.setTimeout = (callback, delay) => { timers.set(++nextTimer, { callback, at: now + delay }); return nextTimer; };
  w.clearTimeout = id => timers.delete(id);
  w.fetch = (_url, init) => new Promise(resolve => requests.push({ body: init.body, resolve }));
  if (legacyLoaded) w.WebiliaWPAnnouncements = true;

  function paint(items = internalItems) {
    internalItems = items;
    for (const list of modal.querySelectorAll('[data-wui-announcement-list]')) {
      list.replaceChildren(...items.filter(entry => entry.state === list.dataset.wuiAnnouncementList).map(entry => {
        const card = d.createElement('article');
        card.dataset.wuiAnnouncementId = entry.id;
        return card;
      }));
    }
    d.querySelector('[data-wui-announcement-count]').textContent = String(items.filter(entry => entry.state === 'active').length);
  }
  async function refresh() {
    if (busy) return;
    busy = true;
    try { paint((await options.load()).items); } catch { /* Shared UI preserves its list on errors. */ }
    finally { busy = false; }
  }
  w.WebiliaUI = { announcements: { init(node, config) {
    options = config;
    node.addEventListener('wui:modal:opened', refresh);
    return { refresh };
  } } };
  d.querySelector('[data-webilia-private-announcements]').dataset.webiliaPrivateAnnouncements = JSON.stringify({
    consumer: 'daytidy', ajaxUrl: '/ajax', nonce: 'abc', items: [publicItem], private_active_remaining_ms: badge,
    labels: { empty_active: 'Nothing active', empty_dismissed: 'Nothing dismissed', error: 'Unavailable' },
  });
  w.eval(source);
  d.dispatchEvent(new w.Event('DOMContentLoaded'));

  return {
    requests, publicItem, localItem, paint, refresh,
    close: () => w.close(),
    dismiss: id => options.dismiss(id),
    open: () => modal.dispatchEvent(new w.Event('wui:modal:opened')),
    setHidden(value) { hidden = value; d.dispatchEvent(new w.Event('visibilitychange')); },
    count: () => Number(d.querySelector('[data-wui-announcement-count]').textContent),
    cards: (state = 'active') => Array.from(modal.querySelectorAll('[data-wui-announcement-list="' + state + '"] article'),
      card => card.dataset.wuiAnnouncementId),
    empty: state => modal.querySelector('[data-wui-announcement-list="' + state + '"]').textContent,
    async advance(milliseconds) {
      now += milliseconds;
      for (const [id, timer] of timers) {
        if (timer.at > now) continue;
        timers.delete(id);
        timer.callback();
      }
      await tick();
    },
    async reply(index, items, success = true, private_active_remaining_ms) {
      requests[index].resolve({ ok: success, json: async () => ({ success, data: { items, private_active_remaining_ms } }) });
      await tick();
    },
  };
}

test('the unopened inbox counts each private lease independently of its cards and an older public adapter', async t => {
  const view = inbox({ badge: [100, 200], legacyLoaded: true });
  t.after(view.close);
  assert.equal(view.count(), 3);
  assert.deepEqual(view.cards(), ['remote:news']);
  await view.advance(100);
  assert.equal(view.count(), 2);
  await view.advance(100);
  assert.equal(view.count(), 1);
  assert.equal(view.requests.length, 0);
});

test('overlapping dismissals use fresh snapshots and stale internal repaint cannot restore rejected or expired cards', async t => {
  const view = inbox();
  t.after(view.close);
  const first = notice('a', 2000);
  const second = notice('b', 2000);
  view.open();
  await tick();
  await view.reply(0, [view.publicItem, first, second]);
  assert.equal(view.count(), 3);

  const a = view.dismiss(first.id);
  const b = assert.rejects(view.dismiss(second.id), /Unavailable/);
  await tick();
  assert.equal(view.requests.length, 2, 'Only one dismissal is submitted at a time.');
  await view.reply(1, [view.publicItem, notice('a', 100, 'dismissed'), second]);
  await a;
  assert.equal(view.requests[2].body.get('id'), second.id);
  assert.deepEqual(view.cards('dismissed'), [first.id]);

  await view.reply(2, [view.publicItem, notice('a', 100, 'dismissed')], false);
  await b;
  view.paint([view.publicItem, first, second, notice('a', 100, 'dismissed')]);
  await tick();
  assert.deepEqual(view.cards(), ['remote:news']);
  assert.deepEqual(view.cards('dismissed'), [first.id]);
  assert.equal(view.count(), 1);

  await view.advance(100);
  view.paint([view.publicItem, notice('a', 100, 'dismissed')]);
  await tick();
  assert.deepEqual(view.cards('dismissed'), []);
  assert.equal(view.empty('dismissed'), 'Nothing dismissed');
});

test('revalidation ignores pre-invalidation responses and anchors deadlines at the start of the actual request', async t => {
  const view = inbox();
  t.after(view.close);
  const old = notice('before-reconnect', 3000);
  const fresh = notice('after-reconnect', 100);
  view.open();
  await tick();
  view.setHidden(true);
  view.setHidden(false);
  await view.reply(0, [view.publicItem, old]);
  assert.equal(view.requests.length, 2);
  assert.deepEqual(view.cards(), ['remote:news']);
  await view.advance(120);
  await view.reply(1, [view.publicItem, view.localItem, fresh]);
  view.paint([view.publicItem, view.localItem, old, fresh]);
  await tick();
  assert.deepEqual(view.cards(), ['remote:news', 'local:consumer:daytidy:note']);
  assert.equal(view.count(), 2);
});

test('returning to a closed inbox refreshes private badge deadlines without requesting card content', async t => {
  const view = inbox({ badge: [1000] });
  t.after(view.close);
  view.setHidden(true);
  view.setHidden(false);
  await tick();
  assert.equal(view.requests[0].body.get('private_count_only'), '1');
  await view.reply(0, [view.publicItem], true, [100, 500]);
  assert.equal(view.count(), 3);
  await view.advance(100);
  assert.equal(view.count(), 2);
  assert.deepEqual(view.cards(), ['remote:news']);
});
