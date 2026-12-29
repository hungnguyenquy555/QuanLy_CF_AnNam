/* Website cart kept in this browser (SRS A04.12): lines with the guest's choices, cleared after a day.
   Prices here are only an estimate; the server prices every line again before ordering. */
window.SiteCart = (function () {
    var KEY = 'an-nam-site-cart';
    var MAX_AGE_MS = 24 * 60 * 60 * 1000;
    var MAX_QTY = 20;

    function empty() {
        return { saved_at: Date.now(), items: [] };
    }

    function load() {
        try {
            var cart = JSON.parse(localStorage.getItem(KEY) || 'null');
            if (!cart || !Array.isArray(cart.items) || Date.now() - (cart.saved_at || 0) > MAX_AGE_MS) {
                return empty();
            }
            return cart;
        } catch (e) {
            return empty();
        }
    }

    // Returns false when the browser refuses to keep the cart (storage full or blocked).
    function save(cart) {
        cart.saved_at = Date.now();
        try {
            localStorage.setItem(KEY, JSON.stringify(cart));
            return true;
        } catch (e) {
            return false;
        }
    }

    // A line is a dish (product_id with its choices) or a combo (combo_id with the dishes picked in it).
    function lineKey(line) {
        if (line.combo_id) {
            return ['combo', line.combo_id, (line.combo_choices || []).slice().sort().join(','), line.note || ''].join('|');
        }
        return [line.product_id, line.size_id || 0, (line.topping_ids || []).slice().sort().join('.'), (line.option_value_ids || []).slice().sort().join('.'), line.note || ''].join('|');
    }

    // Add a line, or add its quantity to the line with the same choices and note. The returned cart has
    // stored === false when the browser did not keep it.
    function add(line) {
        var cart = load();
        line.key = lineKey(line);
        var existing = null;
        for (var i = 0; i < cart.items.length; i++) {
            if (cart.items[i] && cart.items[i].key === line.key) { existing = cart.items[i]; break; }
        }
        if (existing) {
            existing.quantity = Math.min(MAX_QTY, (parseInt(existing.quantity, 10) || 0) + (parseInt(line.quantity, 10) || 1));
        } else {
            cart.items.push(line);
        }
        var stored = save(cart);
        cart.stored = stored;
        return cart;
    }

    // Number of drinks in the cart, for the header badge.
    function count() {
        return load().items.reduce(function (sum, line) { return sum + (parseInt(line && line.quantity, 10) || 0); }, 0);
    }

    function money(amount) {
        return new Intl.NumberFormat('vi-VN').format(amount) + ' ₫';
    }

    function clear() {
        try { localStorage.removeItem(KEY); } catch (e) { /* storage blocked: nothing was kept */ }
    }

    return { load: load, save: save, add: add, count: count, lineKey: lineKey, money: money, clear: clear };
})();
