{{-- The small box that follows the pointer (or keyboard focus) over any element with data-tip, also one added after the page has loaded. Used by the column and ranking charts. --}}
@once
<div class="viz-tip is-lines" id="viz-tip" role="status" hidden></div>
<script>
(() => {
    const tip = document.getElementById('viz-tip');
    let current = null;
    const hide = () => { tip.hidden = true; current?.classList.remove('hover'); current = null; };
    const show = (el, x, y) => {
        if (current !== el) { hide(); }
        current = el;
        el.classList.add('hover');
        tip.textContent = el.dataset.tip;
        tip.hidden = false;
        const box = tip.getBoundingClientRect();
        tip.style.left = Math.min(window.innerWidth - box.width - 8, Math.max(8, x - box.width / 2)) + 'px';
        tip.style.top = Math.max(8, y - box.height - 12) + 'px';
    };
    const withTip = (e) => e.target.closest?.('[data-tip]');
    document.addEventListener('pointermove', (e) => {
        const el = withTip(e);
        if (el) { show(el, e.clientX, e.clientY); } else if (current && !current.isConnected) { hide(); }
    });
    document.addEventListener('pointerout', (e) => { if (current?.contains(e.target) && !current.contains(e.relatedTarget)) { hide(); } });
    document.addEventListener('focusin', (e) => {
        const el = withTip(e);
        if (el) { const box = el.getBoundingClientRect(); show(el, box.left + box.width / 2, box.top); }
    });
    document.addEventListener('focusout', (e) => { if (current?.contains(e.target)) { hide(); } });
})();
</script>
@endonce
