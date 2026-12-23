// The bell at the top of every staff page: keeps the count and the latest notifications current, and shows a small
// card for a new one. Screens that already show new work by themselves (floor, kitchen) get no cards.
(() => {
    const bell = document.querySelector('[data-notify]');
    if (!bell) return;

    const POLL_MS = 20000;
    const CARD_MS = 9000;
    const MAX_CARDS = 3;
    const badge = bell.querySelector('[data-notify-count]');
    const list = bell.querySelector('[data-notify-list]');
    const readAll = bell.querySelector('[data-notify-read-all]');
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const lastShownKey = 'an-nam-notify-' + bell.dataset.notify;
    let timer = null;
    let lastPoll = 0;

    const element = (tag, className, text = '') => {
        const node = document.createElement(tag);
        node.className = className;
        node.textContent = text;
        return node;
    };

    // Opening one also marks it as read, so each is a small form, not a link.
    const row = (item) => {
        const form = element('form', '');
        form.method = 'post';
        form.action = item.open_url;
        const token = element('input', '');
        token.type = 'hidden';
        token.name = '_token';
        token.value = csrf;
        const button = element('button', 'notify-item' + (item.is_unread ? ' is-unread' : ''));
        const icon = element('span', 'notify-icon bg-' + item.color + '-subtle text-' + item.color + '-emphasis');
        icon.setAttribute('aria-hidden', 'true');
        icon.append(element('i', 'bi ' + item.icon));
        const text = element('span', 'notify-text');
        text.append(element('strong', '', item.title), element('span', '', item.message), element('small', '', item.when + (item.is_resolved ? ' · Đã xử lý' : '')));
        button.append(icon, text);
        form.append(token, button);
        return form;
    };

    const show = (feed) => {
        badge.textContent = feed.unread > 99 ? '99+' : feed.unread;
        badge.hidden = feed.unread === 0;
        readAll.hidden = feed.unread === 0;
        bell.querySelector('button').setAttribute('aria-label', feed.unread ? 'Thông báo, ' + feed.unread + ' chưa đọc' : 'Thông báo');
        list.replaceChildren(...(feed.latest.length ? feed.latest.map(row) : [element('p', 'notify-none', 'Chưa có thông báo.')]));
    };

    // Several open tabs share one browser store, so a new notification pops up once, not once per tab.
    const showCards = (items) => {
        const newest = Math.max(0, ...items.map((item) => item.id));
        let lastShown = null;
        try {
            lastShown = localStorage.getItem(lastShownKey);
            localStorage.setItem(lastShownKey, Math.max(newest, Number(lastShown)));
        } catch (error) { return; }
        if (lastShown === null || document.querySelector('#live-region, #kds-offline')) return;

        const fresh = items.filter((item) => item.is_unread && item.id > Number(lastShown));
        if (!fresh.length) return;
        let stack = document.querySelector('.notify-stack');
        if (!stack) {
            stack = element('div', 'notify-stack');
            stack.setAttribute('role', 'status');
            document.body.append(stack);
        }
        fresh.slice(0, MAX_CARDS).reverse().forEach((item) => {
            const card = element('div', 'notify-popup');
            const close = element('button', 'btn-close');
            close.type = 'button';
            close.setAttribute('aria-label', 'Đóng');
            close.addEventListener('click', () => card.remove());
            card.append(row(item), close);
            stack.append(card);
            setTimeout(() => card.remove(), CARD_MS);
        });
    };

    const poll = async () => {
        clearTimeout(timer);
        if (document.hidden) return;
        lastPoll = Date.now();
        try {
            const response = await fetch(bell.dataset.notifyFeed, { headers: { Accept: 'application/json' } });
            if (response.status === 401 || response.redirected) {
                list.replaceChildren(element('p', 'notify-none', 'Phiên đăng nhập đã hết. Tải lại trang để đăng nhập.'));
                return;
            }
            if (response.ok) {
                const feed = await response.json();
                show(feed);
                showCards(feed.latest);
            }
        } catch (error) { /* offline or restarting: try again next time */ }
        timer = setTimeout(poll, POLL_MS);
    };

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden && Date.now() - lastPoll > POLL_MS) poll();
        else if (!document.hidden) { clearTimeout(timer); timer = setTimeout(poll, POLL_MS); }
    });
    bell.addEventListener('show.bs.dropdown', () => { if (Date.now() - lastPoll > 5000) poll(); });
    poll();
})();
