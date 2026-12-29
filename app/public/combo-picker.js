/* Choosing a combo on every ordering screen: counter, POS, table QR and website (SRS D04.06, D04.10, A03.19).
   Shows the dishes in the combo and lets the person pick a dish in each group. Every screen keeps its own cart, and the
   server checks and prices the combo again. A choice is "GROUP|product id|size id", as App\Support\ComboLines sends it. */
window.ComboPicker = (function () {
    var CSS = '.cbp{--cbp-bg:var(--panel,var(--g-surface,#fff));--cbp-ink:var(--ink,var(--g-text,var(--s-text,#2a211b)));--cbp-muted:var(--ink-muted,var(--g-muted,var(--s-muted,#5f544b)));'
        + '--cbp-line:var(--line,var(--g-line,var(--s-line,#ebe4dc)));--cbp-soft:var(--sunken,var(--g-cream,var(--s-cream,#f6f3ef)));--cbp-brand:var(--brand,var(--g-brown,var(--s-brown,#7a4428)));'
        + 'width:min(480px,calc(100vw - 2rem));max-width:none;max-height:calc(100vh - 3rem);padding:0;border:0;border-radius:18px;overflow:hidden;background:var(--cbp-bg);color:var(--cbp-ink);box-shadow:0 24px 60px rgba(30,19,13,.3)}'
        + '.cbp::backdrop{background:rgba(30,19,13,.45)}'
        + '.cbp form{display:flex;flex-direction:column;max-height:calc(100vh - 3rem);margin:0}'
        + '.cbp-head{display:flex;gap:12px;align-items:flex-start;padding:16px 18px;border-bottom:1px solid var(--cbp-line)}'
        + '.cbp-thumb{flex:none;width:56px;height:56px;border-radius:12px;overflow:hidden;background:var(--cbp-soft);display:flex;align-items:center;justify-content:center;font-size:1.6rem}'
        + '.cbp-thumb img{width:100%;height:100%;object-fit:cover}'
        + '.cbp-head h2{margin:0;font-size:1.1rem;font-weight:700;line-height:1.3;color:inherit}'
        + '.cbp-head p{margin:2px 0 0;font-size:.875rem;color:var(--cbp-muted)}'
        + '.cbp-close{margin-left:auto;flex:none;width:36px;height:36px;border:0;border-radius:50%;background:var(--cbp-soft);color:inherit;font-size:1.2rem;line-height:1;cursor:pointer}'
        + '.cbp-body{overflow-y:auto;padding:4px 18px 16px}'
        + '.cbp-group{border:0;margin:0;padding:14px 0 0;min-width:0}'
        + '.cbp-group legend,.cbp-title{display:block;float:none;width:100%;margin:0 0 6px;padding:0;font-size:.95rem;font-weight:700;color:inherit}'
        + '.cbp-group legend small{margin-left:6px;font-weight:500;color:var(--cbp-muted)}'
        + '.cbp ul{margin:0;padding:0;list-style:none}'
        + '.cbp li{padding:3px 0}.cbp li::before{content:"✓";margin-right:8px;color:var(--cbp-brand);font-weight:700}'
        + '.cbp-row{display:flex;align-items:center;gap:10px;min-height:46px;padding:6px 12px;margin-top:6px;border:1px solid var(--cbp-line);border-radius:12px;cursor:pointer}'
        + '.cbp-row.is-on{border-color:var(--cbp-brand);box-shadow:inset 0 0 0 1px var(--cbp-brand)}'
        + '.cbp-row input{flex:none;width:18px;height:18px;margin:0;accent-color:var(--cbp-brand)}'
        + '.cbp-row em{margin-left:auto;font-style:normal;font-size:.875rem;color:var(--cbp-muted);white-space:nowrap}'
        + '.cbp-qty{display:inline-flex;align-items:center;flex:none;border:1px solid var(--cbp-line);border-radius:12px;background:var(--cbp-bg)}'
        + '.cbp-qty button{width:40px;height:40px;border:0;background:none;color:inherit;font-size:1.2rem;cursor:pointer}.cbp-qty button:disabled{opacity:.35;cursor:default}'
        + '.cbp-qty output{min-width:24px;text-align:center;font-weight:700}'
        + '.cbp-row .cbp-qty{margin-left:10px}.cbp-row em+.cbp-qty{margin-left:0}'
        + '.cbp textarea{display:block;width:100%;box-sizing:border-box;padding:10px 12px;border:1px solid var(--cbp-line);border-radius:12px;background:var(--cbp-bg);color:inherit;font:inherit;resize:vertical}'
        + '.cbp-foot{padding:12px 18px 16px;border-top:1px solid var(--cbp-line);background:var(--cbp-soft)}'
        + '.cbp-hint{margin:0 0 8px;font-size:.875rem;color:var(--cbp-muted)}'
        + '.cbp-actions{display:flex;gap:12px;align-items:center}.cbp-actions>button{flex:1;min-height:44px}'
        + '@media (max-width:575px){.cbp{width:100vw;margin:auto 0 0;border-radius:18px 18px 0 0;max-height:90vh}.cbp form{max-height:90vh}}';

    var dialog = null;
    var ui = {};
    var state = null;

    function money(value) { return new Intl.NumberFormat('vi-VN').format(value) + ' ₫'; }

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined) { node.textContent = text; }
        return node;
    }

    function button(className, text, label, onClick) {
        var node = el('button', className, text);
        node.type = 'button';
        if (label) { node.setAttribute('aria-label', label); }
        node.addEventListener('click', onClick);
        return node;
    }

    function find(combo, key) {
        for (var i = 0; i < combo.groups.length; i++) {
            for (var j = 0; j < combo.groups[i].options.length; j++) {
                if (combo.groups[i].options[j].key === key) { return combo.groups[i].options[j]; }
            }
        }
        return null;
    }

    function times(choices, key) { return choices.filter(function (choice) { return choice === key; }).length; }

    function picked(group, choices) {
        return group.options.reduce(function (sum, option) { return sum + times(choices, option.key); }, 0);
    }

    // Price of one combo with these choices.
    function price(combo, choices) {
        return (choices || []).reduce(function (sum, key) { var option = find(combo, key); return sum + (option ? option.extra : 0); }, combo.price);
    }

    // Whether a saved choice can still be ordered: dishes still offered, right number in every group.
    function fits(combo, choices) {
        choices = choices || [];
        return choices.every(function (key) { return find(combo, key) !== null; }) && combo.groups.every(function (group) {
            var number = picked(group, choices);
            return number >= group.min && number <= group.max;
        });
    }

    // The dishes in one combo as text, for example ["2 × Bạc xỉu (M)", "Trà đào"].
    function dishes(combo, choices) {
        var named = function (number, name) { return (number > 1 ? number + ' × ' : '') + name; };
        var names = combo.items.map(function (item) { return named(item.quantity, item.name); });
        combo.groups.forEach(function (group) {
            group.options.forEach(function (option) {
                var number = times(choices || [], option.key);
                if (number) { names.push(named(number, option.name)); }
            });
        });
        return names;
    }

    function limits(group) {
        if (group.min === group.max) { return 'Chọn ' + group.min; }
        return group.min > 0 ? 'Chọn ' + group.min + ' đến ' + group.max : 'Tùy chọn, tối đa ' + group.max;
    }

    function setTimes(key, number) {
        state.choices = state.choices.filter(function (choice) { return choice !== key; });
        for (var i = 0; i < number; i++) { state.choices.push(key); }
        refresh();
    }

    function stepper(label, onStep) {
        var box = el('span', 'cbp-qty');
        box.setAttribute('role', 'group');
        box.setAttribute('aria-label', label);
        var output = el('output', '', '0');
        var minus = button('', '−', 'Giảm ' + label, function () { onStep(-1); });
        var plus = button('', '+', 'Tăng ' + label, function () { onStep(1); });
        box.append(minus, output, plus);
        return { box: box, output: output, minus: minus, plus: plus };
    }

    // One dish only: radio buttons. Several dishes: a counter on each, so the same dish can be taken twice.
    function groupNode(group, index) {
        var set = el('fieldset', 'cbp-group');
        var legend = el('legend', '', group.name);
        legend.append(el('small', '', limits(group)));
        set.append(legend);
        if (group.max === 1) {
            (group.min === 0 ? [{ key: '', name: 'Không chọn', extra: 0 }] : []).concat(group.options).forEach(function (option) {
                var row = el('label', 'cbp-row');
                var input = el('input');
                input.type = 'radio';
                input.name = 'cbp-' + index;
                input.checked = option.key === '' ? picked(group, state.choices) === 0 : times(state.choices, option.key) > 0;
                input.addEventListener('change', function () {
                    state.choices = state.choices.filter(function (choice) { return !group.options.some(function (other) { return other.key === choice; }); });
                    if (option.key !== '') { state.choices.push(option.key); }
                    refresh();
                });
                row.append(input, el('span', '', option.name));
                if (option.extra) { row.append(el('em', '', '+' + money(option.extra))); }
                ui.updates.push(function () { row.classList.toggle('is-on', input.checked); });
                set.append(row);
            });
            return set;
        }
        group.options.forEach(function (option) {
            var row = el('div', 'cbp-row');
            row.style.cursor = 'default';
            var counter = stepper(option.name, function (step) { setTimes(option.key, times(state.choices, option.key) + step); });
            var extra = el('em', '', option.extra ? '+' + money(option.extra) : '');
            row.append(el('span', '', option.name), extra, counter.box);
            ui.updates.push(function () {
                var number = times(state.choices, option.key);
                counter.output.textContent = number;
                counter.minus.disabled = number === 0;
                counter.plus.disabled = picked(group, state.choices) >= group.max;
                row.classList.toggle('is-on', number > 0);
            });
            set.append(row);
        });
        return set;
    }

    function refresh() {
        ui.updates.forEach(function (update) { update(); });
        var missing = state.combo.groups.filter(function (group) { return picked(group, state.choices) < group.min; })[0];
        ui.hint.hidden = !missing;
        ui.hint.textContent = missing ? 'Hãy chọn đủ món ở “' + missing.name + '”.' : '';
        ui.quantity.output.textContent = state.quantity;
        ui.quantity.minus.disabled = state.quantity <= 1;
        ui.quantity.plus.disabled = state.quantity >= state.max;
        ui.submit.disabled = !!missing;
        ui.submit.textContent = state.button + ' · ' + money(price(state.combo, state.choices) * state.quantity);
    }

    function build() {
        var style = el('style');
        style.textContent = CSS;
        document.head.append(style);
        dialog = el('dialog', 'cbp');
        dialog.setAttribute('aria-labelledby', 'cbp-name');
        var form = el('form');
        form.method = 'dialog';
        var head = el('header', 'cbp-head');
        ui.thumb = el('span', 'cbp-thumb');
        ui.thumb.setAttribute('aria-hidden', 'true');
        ui.name = el('h2');
        ui.name.id = 'cbp-name';
        ui.about = el('p');
        var title = el('div');
        title.append(ui.name, ui.about);
        head.append(ui.thumb, title, button('cbp-close', '×', 'Đóng', function () { dialog.close(); }));
        ui.body = el('div', 'cbp-body');
        var foot = el('footer', 'cbp-foot');
        ui.hint = el('p', 'cbp-hint');
        ui.hint.setAttribute('role', 'status');
        ui.quantity = stepper('số combo', function (step) { state.quantity = Math.max(1, Math.min(state.max, state.quantity + step)); refresh(); });
        ui.submit = el('button');
        ui.submit.type = 'submit';
        var actions = el('div', 'cbp-actions');
        actions.append(ui.quantity.box, ui.submit);
        foot.append(ui.hint, actions);
        form.append(head, ui.body, foot);
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var result = { choices: state.choices.slice().sort(), quantity: state.quantity, note: ui.note.value.trim() };
            var done = state.done;
            dialog.close();
            done(result);
        });
        dialog.append(form);
        dialog.addEventListener('click', function (event) { if (event.target === dialog) { dialog.close(); } });
        document.body.append(dialog);
    }

    // Open the dialog. current: { choices, quantity, note, max, button (text), buttonClass }.
    // done({ choices, quantity, note }) runs when the person confirms.
    function open(combo, current, done) {
        if (!dialog) { build(); }
        state = {
            combo: combo, done: done, max: current.max || 20, button: current.button || 'Thêm vào đơn', quantity: current.quantity || 1,
            choices: (current.choices || []).filter(function (key) { return find(combo, key) !== null; })
        };
        ui.updates = [];
        ui.thumb.textContent = combo.image ? '' : '🎁';
        if (combo.image) { var image = el('img'); image.src = combo.image; image.alt = ''; ui.thumb.append(image); }
        ui.name.textContent = combo.name;
        ui.about.textContent = combo.description || '';
        ui.about.hidden = !combo.description;
        ui.submit.className = current.buttonClass || '';
        ui.body.replaceChildren();
        if (combo.items.length) {
            var list = el('ul');
            dishes({ items: combo.items, groups: [] }, []).forEach(function (name) { list.append(el('li', '', name)); });
            var fixed = el('div', 'cbp-group');
            fixed.append(el('strong', 'cbp-title', 'Trong combo có'), list);
            ui.body.append(fixed);
        }
        combo.groups.forEach(function (group, index) { ui.body.append(groupNode(group, index)); });
        var noteBox = el('label', 'cbp-group');
        noteBox.style.display = 'block';
        ui.note = el('textarea');
        ui.note.rows = 2;
        ui.note.maxLength = 300;
        ui.note.placeholder = 'Ví dụ: ít ngọt, không ống hút';
        ui.note.value = current.note || '';
        noteBox.append(el('span', 'cbp-title', 'Ghi chú cho cả combo'), ui.note);
        ui.body.append(noteBox);
        refresh();
        dialog.showModal();
        ui.body.scrollTop = 0;
    }

    return { open: open, price: price, fits: fits, dishes: dishes };
})();
