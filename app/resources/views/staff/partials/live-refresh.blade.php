{{-- Live updates for staff screens: polls a cheap fingerprint, swaps #live-region when data changes, beeps on new work. --}}
@push('head')
<style>
    .ticket-late { border-color: var(--bs-danger) !important; box-shadow: 0 0 0 2px rgba(var(--bs-danger-rgb), .25); }
    .ticket-late .ticket-wait { color: var(--bs-danger) !important; font-weight: 700; }
</style>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const region = document.getElementById('live-region');
    if (! region) { return; }
    const connection = document.createElement('div');
    connection.className = 'small text-muted mb-2';
    connection.setAttribute('role', 'status');
    connection.setAttribute('aria-live', 'polite');
    connection.textContent = 'Đang kết nối để nhận lượt gọi mới…';
    region.before(connection);
    const showConnection = (message, failed = false) => {
        connection.textContent = message;
        connection.className = failed ? 'alert alert-warning py-2 mb-2' : 'small text-muted mb-2';
    };
    const toggle = document.getElementById('sound-toggle');
    const pulseUrl = @json(route('staff.pulse'));
    let state = null, alertKey = null, audio = null, busy = false;
    const soundOn = () => localStorage.getItem('cafe-sound') === 'on';
    const ensureAudio = () => {
        const Ctx = window.AudioContext || window.webkitAudioContext;
        if (! audio && Ctx) { audio = new Ctx(); }
        if (audio && audio.state === 'suspended') { audio.resume(); }
    };
    const beep = () => {
        if (! soundOn() || ! audio || audio.state !== 'running') { return; }
        [0, 0.25].forEach((offset) => {
            const osc = audio.createOscillator(), gain = audio.createGain(), at = audio.currentTime + offset;
            osc.frequency.value = 880; osc.connect(gain); gain.connect(audio.destination);
            gain.gain.setValueAtTime(0.0001, at); gain.gain.exponentialRampToValueAtTime(0.3, at + 0.02); gain.gain.exponentialRampToValueAtTime(0.0001, at + 0.18);
            osc.start(at); osc.stop(at + 0.2);
        });
    };
    const renderToggle = () => {
        if (! toggle) { return; }
        toggle.innerHTML = soundOn() ? '<i class="bi bi-volume-up me-1"></i> Âm báo: bật' : '<i class="bi bi-volume-mute me-1"></i> Bật âm báo';
        toggle.classList.toggle('btn-success', soundOn());
        toggle.classList.toggle('btn-outline-secondary', ! soundOn());
    };
    toggle?.addEventListener('click', () => { localStorage.setItem('cafe-sound', soundOn() ? 'off' : 'on'); ensureAudio(); renderToggle(); beep(); });
    document.addEventListener('pointerdown', () => { if (soundOn()) { ensureAudio(); } }, { once: true });
    const isEditing = () => {
        const active = document.activeElement;
        if (active && region.contains(active) && ['INPUT', 'TEXTAREA', 'SELECT'].includes(active.tagName)) { return true; }
        return [...region.querySelectorAll('input:not([type=hidden]), textarea')].some((field) => field.value !== '') || region.querySelector('.collapse.show, .collapsing') !== null;
    };
    const tick = () => {
        const warn = Number(region.dataset.warn || 0);
        region.querySelectorAll('[data-since]').forEach((el) => {
            const minutes = Math.max(0, Math.floor((Date.now() - Date.parse(el.dataset.since)) / 60000));
            el.textContent = minutes + ' phút';
            const card = el.closest('[data-ticket]');
            if (card && warn) { card.classList.toggle('ticket-late', minutes >= warn && card.dataset.done !== '1'); }
        });
    };
    const poll = async () => {
        if (busy || document.hidden) { return; }
        busy = true;
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 10000);
        try {
            const response = await fetch(pulseUrl, { headers: { Accept: 'application/json' }, cache: 'no-store', signal: controller.signal });
            if (! response.ok) { if (response.status === 401 || response.status === 419) { location.reload(); } throw new Error('pulse unavailable'); }
            const data = await response.json();
            showConnection('Đã kết nối · kiểm tra lượt gọi mới mỗi 5 giây');
            if (alertKey !== null && data.alert !== alertKey) { beep(); }
            alertKey = data.alert;
            if (state === null) { state = data.state; return; }
            if (data.state !== state && ! isEditing()) {
                const pageResponse = await fetch(location.href, { cache: 'no-store', signal: controller.signal });
                if (! pageResponse.ok || pageResponse.redirected) { throw new Error('screen unavailable'); }
                const html = await pageResponse.text();
                const fresh = new DOMParser().parseFromString(html, 'text/html').getElementById('live-region');
                if (! fresh) { throw new Error('missing live region'); }
                if (fresh) {
                    const scrolls = [...region.querySelectorAll('[data-keep-scroll][id]')].map((el) => [el.id, el.scrollTop]);
                    region.innerHTML = fresh.innerHTML; region.dataset.warn = fresh.dataset.warn || '';
                    scrolls.forEach(([id, top]) => { const el = document.getElementById(id); if (el) { el.scrollTop = top; } });
                    tick();
                }
                state = data.state;
            }
        } catch (error) {
            showConnection('Chưa cập nhật được dữ liệu. Đang tự kết nối lại, hãy kiểm tra mạng trước khi nhận đơn mới.', true);
        } finally {
            clearTimeout(timeout);
            busy = false;
        }
    };
    renderToggle(); tick(); poll();
    setInterval(poll, 5000);
    setInterval(tick, 30000);
});
</script>
@endpush
