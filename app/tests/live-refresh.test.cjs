const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

test('quầy báo mất kết nối và tải bù khi HTML cập nhật từng bị lỗi', async () => {
  const source = fs.readFileSync(path.join(__dirname, '../resources/views/staff/partials/live-refresh.blade.php'), 'utf8');
  const script = source.match(/<script>([\s\S]*?)<\/script>/)[1]
    .replace("@json(route('staff.pulse'))", "'/staff/pulse'");
  const region = { dataset: {}, innerHTML: 'old', querySelectorAll: () => [], querySelector: () => null, contains: () => false, before: () => {} };
  const status = { setAttribute: () => {} };
  let poll, expire, state = 'A', offline = false, stalled = false, invalidHtml = false, pageRequests = 0;
  const context = {
    AbortController, setTimeout: callback => { expire = callback; return 1; }, clearTimeout: () => {},
    document: { hidden: false, activeElement: null,
      getElementById: id => id === 'live-region' ? region : null,
      createElement: () => status,
      addEventListener: (event, callback) => { if (event === 'DOMContentLoaded') callback(); } },
    localStorage: { getItem: () => 'off' }, window: {},
    location: { href: '/staff', reload: () => {} },
    setInterval: (callback, delay) => { if (delay === 5000) poll = callback; },
    fetch: async (url, options) => {
      if (stalled) return new Promise((resolve, reject) => options.signal.addEventListener('abort', () => reject(new Error('timeout'))));
      if (offline) throw new Error('network unavailable');
      if (url === '/staff/pulse') return { ok: true, json: async () => ({ state, alert: state }) };
      pageRequests++;
      return { ok: true, redirected: false, text: async () => invalidHtml ? 'invalid' : 'new' };
    },
    DOMParser: class { parseFromString(html) { return { getElementById: () => html === 'new' ? { innerHTML: 'updated', dataset: {} } : null }; } },
  };
  vm.runInNewContext(script, context);
  await new Promise(resolve => setImmediate(resolve));
  offline = true;
  await poll();
  assert.match(status.textContent, /Chưa cập nhật được/);
  assert.equal(region.innerHTML, 'old');
  offline = false;
  state = 'B';
  invalidHtml = true;
  await poll();
  assert.equal(region.innerHTML, 'old');
  assert.match(status.textContent, /Chưa cập nhật được/);
  invalidHtml = false;
  await poll();
  assert.equal(pageRequests, 2, 'phải tải lại cùng phiên bản sau lần HTML lỗi');
  assert.equal(region.innerHTML, 'updated');
  assert.match(status.textContent, /Đã kết nối/);
  stalled = true;
  const waiting = poll();
  expire();
  await waiting;
  assert.match(status.textContent, /Chưa cập nhật được/);
  stalled = false;
  await poll();
  assert.match(status.textContent, /Đã kết nối/, 'kết nối treo không khóa vòng đồng bộ tiếp theo');
});
