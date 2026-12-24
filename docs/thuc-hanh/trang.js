/* Bộ máy của bản thực hành: đọc các bước trong bai.js, chỉ chỗ bấm trên màn hình thật, và làm hộ khi được nhờ. */
(() => {
'use strict';
const $ = (id) => document.getElementById(id);
const { VAI, CHUONG, HINH } = window.BAI;
const man = $('man'), che = $('che'), vong = $('vong'), chuot = $('chuot');
const nghi = (ms) => new Promise((xong) => setTimeout(xong, ms));
const tien = (so) => new Intl.NumberFormat('vi-VN').format(so) + ' ₫';
const tt = { ch: 0, b: 0, phien: 0, vai: null, tuChay: false, nhanh: false, xong: false, daBam: false, dangTai: false, z: 1, muc: null, chuot: null, dc: {}, tieng: true, doc: false };
const buocNay = () => CHUONG[tt.ch].buoc[tt.b];
const trangTrong = () => { try { return man.contentDocument; } catch { return null; } };
const chuDam = (chu) => (chu || '').replace(/[&<>]/g, (k) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;' }[k])).replace(/\*\*(.+?)\*\*/g, '<b>$1</b>');
const chuTron = (chu) => (chu || '').replace(/\*\*/g, '');
const giaTri = (v) => (typeof v === 'function' ? v(tt.dc) : v);

/* ---------- Màn hình thật trong khung ---------- */
man.addEventListener('load', () => {
    tt.dangTai = false;
    const d = trangTrong(), w = man.contentWindow;
    if (!d) { return; }
    $('dia-chi').textContent = d.title.replace(/ · An Nam.*$/, '') || 'An Nam Café';
    w.addEventListener('beforeunload', () => { tt.dangTai = true; });
    d.addEventListener('click', (e) => { if (e.isTrusted) { nguoiBam(e); } }, true);
    for (const loai of ['input', 'change']) { d.addEventListener(loai, (e) => { if (e.isTrusted) { tt.daBam = true; } }, true); }
    const hoiThat = w.confirm.bind(w);
    w.confirm = (cau) => (tt.dangLam ? true : hoiThat(cau));
    w.print = () => {};
});
async function moTrang(duong) {
    tt.dangTai = true;
    const taiXong = new Promise((xong) => man.addEventListener('load', xong, { once: true }));
    man.contentWindow.location.replace(duong);
    await Promise.race([taiXong, nghi(15000)]);
    tt.dangTai = false;
}
/* Màn cũ vẫn tự hỏi máy chủ vài giây một lần; tắt nó trước khi đổi vai để không ghi đè phiên đăng nhập mới. */
const tatMan = () => moTrang('about:blank');
const coHien = (m) => m && m.getClientRects().length > 0;
function tim(cach) {
    const d = trangTrong();
    if (!d || !cach) { return null; }
    try { const m = typeof cach === 'function' ? cach(d, tt.dc) : d.querySelector(cach); return coHien(m) ? m : null; } catch { return null; }
}
async function choMuc(cach, han = 9000) {
    for (const het = Date.now() + han; Date.now() < het;) {
        const m = !tt.dangTai && tim(cach);
        if (m) { return m; }
        await nghi(90);
    }
    return null;
}

/* ---------- Máy quay: thu phóng quanh chỗ cần bấm ---------- */
const khoMan = () => (tt.loai === 'dien-thoai' ? { w: 390, h: 760, tren: 11, trai: 11, W: 412, H: 782 } : { w: 1280, h: 760, tren: 38, trai: 0, W: 1280, H: 798 });
function viTri(m) { const r = m.getBoundingClientRect(); return { x: r.left, y: r.top, w: r.width, h: r.height }; }
function quay(m, phong = 0) {
    const s = $('san-khau').getBoundingClientRect(), k = khoMan(), le = 16;
    const vua = Math.min((s.width - le * 2) / k.W, (s.height - le * 2) / k.H);
    let z = vua, x = 0, y = 0;
    if (m && phong) {
        const r = viTri(m);
        z = Math.max(vua, Math.min(Math.max(vua * phong, .95), 1.9, s.width * .86 / r.w, s.height * .78 / r.h));
        x = s.width / 2 - (r.x + r.w / 2 + k.trai) * z;
        y = s.height / 2 - (r.y + r.h / 2 + k.tren) * z;
    }
    const giu = (v, dai, khung) => (dai * z <= khung - le ? (khung - dai * z) / 2 : Math.max(khung - dai * z - le, Math.min(le, v)));
    tt.z = z;
    $('may').classList.toggle('tuc-thi', tt.nhanh);
    $('may').style.transform = `translate(${giu(x, k.W, s.width)}px, ${giu(y, k.H, s.height)}px) scale(${z})`;
    if (tt.chuot) { chuot.style.transform = dangChuot(tt.chuot); }
}
window.addEventListener('resize', () => quay(tt.muc && tt.muc.isConnected ? tt.muc : null, tt.phong));

/* ---------- Vòng sáng và lớp mờ ---------- */
function veVong() {
    requestAnimationFrame(veVong);
    if (che.hidden) { return; }
    if (tt.cachTim && (!tt.muc || !tt.muc.isConnected || !coHien(tt.muc))) { tt.muc = tim(tt.cachTim); }
    const co = tt.muc && coHien(tt.muc), k = khoMan();
    che.style.visibility = co ? 'visible' : 'hidden';
    if (!co) { return; }
    const r = viTri(tt.muc), d = 7;
    const x = Math.max(0, r.x - d), y = Math.max(0, r.y - d), x2 = Math.min(k.w, r.x + r.w + d), y2 = Math.min(k.h, r.y + r.h + d);
    const o = [[0, 0, k.w, y], [0, y, x, y2 - y], [x2, y, k.w - x2, y2 - y], [0, y2, k.w, k.h - y2]];
    che.querySelectorAll('.toi').forEach((t, i) => { const [a, b, c, e] = o[i]; t.style.cssText = `left:${a}px;top:${b}px;width:${Math.max(0, c)}px;height:${Math.max(0, e)}px`; });
    vong.style.cssText = `left:${x}px;top:${y}px;width:${Math.max(0, x2 - x)}px;height:${Math.max(0, y2 - y)}px`;
    vong.classList.toggle('duoi', y < 46);
}
requestAnimationFrame(veVong);
function chiVao(cach, m, kieu = '', chu = '') {
    tt.cachTim = cach; tt.muc = m; tt.kieuVong = kieu;
    vong.className = 'vong ' + kieu;
    $('vong-chu').textContent = chu;
    che.classList.toggle('chi-xem', kieu !== '');
    che.hidden = !m || $('tu-do').checked;
}
che.addEventListener('click', () => {
    vong.classList.remove('rung'); void vong.offsetWidth; vong.classList.add('rung');
    nhac('Bấm vào ô có viền vàng nhé. Muốn thử chỗ khác, đánh dấu **Bấm tự do**.');
});
che.addEventListener('wheel', (e) => { man.contentWindow.scrollBy(0, e.deltaY); }, { passive: true });

/* ---------- Con chuột, tiếng bấm, đọc to ---------- */
const dangChuot = (p) => `translate(${p.x}px, ${p.y}px) scale(${1 / tt.z})`;
async function diChuot(x, y, ms) {
    const k = khoMan(), cu = tt.chuot || { x: k.w * .62, y: k.h * .86 };
    const giua = { x: (cu.x + x) / 2 + (y - cu.y) * .1, y: (cu.y + y) / 2 - (x - cu.x) * .1 };
    chuot.classList.add('hien');
    chuot.style.transform = dangChuot({ x, y });
    chuot.animate([{ transform: dangChuot(cu) }, { transform: dangChuot(giua), offset: .5 }, { transform: dangChuot({ x, y }) }], { duration: ms, easing: 'cubic-bezier(.45,.05,.25,1)' });
    tt.chuot = { x, y };
    await nghi(ms);
}
function lanToa(x, y) {
    for (const tre of [0, 140]) {
        const l = document.createElement('span');
        l.className = 'lan'; l.style.left = x + 'px'; l.style.top = y + 'px'; l.style.animationDelay = tre + 'ms';
        $('khung-man').append(l); setTimeout(() => l.remove(), 900);
    }
    tiengBam();
}
let loa;
function tiengBam() {
    if (!tt.tieng || tt.nhanh) { return; }
    try {
        loa ||= new AudioContext();
        const luc = loa.currentTime, nguon = loa.createOscillator(), to = loa.createGain();
        nguon.type = 'triangle'; nguon.frequency.setValueAtTime(2100, luc); nguon.frequency.exponentialRampToValueAtTime(700, luc + .025);
        to.gain.setValueAtTime(.16, luc); to.gain.exponentialRampToValueAtTime(.001, luc + .045);
        nguon.connect(to).connect(loa.destination); nguon.start(luc); nguon.stop(luc + .05);
    } catch { /* máy không có loa */ }
}
// Chỉ dùng giọng có sẵn trên máy, để lời đọc không gửi ra ngoài.
const giong = () => (window.speechSynthesis ? speechSynthesis.getVoices().find((g) => g.localService && g.lang.toLowerCase().startsWith('vi')) : null);
const xetGiong = () => { $('nut-doc').hidden = !giong(); };
if (window.speechSynthesis) { speechSynthesis.addEventListener('voiceschanged', xetGiong); xetGiong(); }
function docTo(chu) {
    const g = tt.doc && !tt.nhanh && giong();
    if (!g || !chu) { return Promise.resolve(false); }
    speechSynthesis.cancel();
    return new Promise((xong) => {
        const cau = new SpeechSynthesisUtterance(chuTron(chu)); cau.voice = g; cau.lang = g.lang; cau.rate = 1.03;
        cau.onend = cau.onerror = () => xong(true); setTimeout(() => xong(true), 30000);
        speechSynthesis.speak(cau);
    });
}

/* ---------- Bảng lời ---------- */
const nhac = (chu) => { $('nhac').hidden = !chu; $('nhac').innerHTML = chuDam(chu); };
function veVai(o, ma) { o.style.setProperty('--mau', VAI[ma].mau); o.innerHTML = `<svg viewBox="0 0 24 24">${HINH[VAI[ma].hinh]}</svg>`; }
function veBang() {
    const c = CHUONG[tt.ch], b = buocNay(), ma = b.vai || tt.vai || c.vai || 'khach';
    veVai($('vai-hinh'), ma); $('vai-ten').textContent = VAI[ma].ten;
    $('vai').hidden = !!b.the;
    $('so-buoc').textContent = `${c.ten} · bước ${tt.b + 1}/${c.buoc.length}`;
    $('buoc-ten').textContent = b.ten;
    $('buoc-lam').innerHTML = chuDam(giaTri(b.lam));
    $('ket-qua').hidden = true; nhac('');
    $('tien-do').style.width = (tt.b / c.buoc.length * 100) + '%';
    $('nut-lui').disabled = tt.b === 0 && tt.ch === 0;
    document.querySelector('.bang-cuon').scrollTop = 0;
    veNut();
}
function veNut() {
    const b = buocNay(), canBam = !tt.xong && !b.the && b.kieu !== 'xem';
    $('nut-tiep').hidden = canBam; $('nut-giup').hidden = !canBam;
    $('nut-giup').disabled = !!tt.dangLam || tt.tuChay;
    const cuoi = tt.ch === CHUONG.length - 1 && tt.b === CHUONG[tt.ch].buoc.length - 1;
    $('nut-tiep').textContent = cuoi ? 'Về màn mở đầu' : tt.b === CHUONG[tt.ch].buoc.length - 1 ? 'Sang chương sau' : 'Tiếp tục';
    $('nut-chay').textContent = tt.tuChay ? 'Tạm dừng' : 'Tự chạy';
}
function veChuong() {
    const xong = daXong();
    $('chuong').innerHTML = CHUONG.map((c, i) => `<button type="button" data-ch="${i}" class="${i === tt.ch ? 'dang-o' : i < tt.ch || xong.includes(i) ? 'da-qua' : ''}"${i === tt.ch ? ' aria-current="step"' : ''}>${i + 1}. ${c.ten}</button>`).join('');
    $('chuong').children[tt.ch]?.scrollIntoView({ block: 'nearest', inline: 'center' });
    $('muc-luc').innerHTML = CHUONG.map((c, i) => `<li class="${xong.includes(i) ? 'xong' : ''}"><button type="button" data-ch="${i}"><strong>${i + 1}. ${c.ten}</strong><span>${c.tom}</span><small>${xong.includes(i) ? 'Đã làm xong' : c.buoc.length + ' bước'}</small></button></li>`).join('');
}
const daXong = () => { try { return JSON.parse(localStorage.getItem('thuc-hanh-xong') || '[]'); } catch { return []; } };
function ghiXong(ch) { const ds = daXong(); if (!ds.includes(ch)) { localStorage.setItem('thuc-hanh-xong', JSON.stringify([...ds, ch])); } }

/* ---------- Ba dòng chảy ---------- */
const TT_MON = { choxn: ['Chờ xác nhận', '--kho'], tuchoi: ['Quán từ chối', '--huy'], pending: ['Chờ pha', '--phu'], preparing: ['Đang pha', '--mon'], ready: ['Chờ mang ra', '--mang'], served: ['Đã giao', '--tien'], cancelled: ['Đã hủy', '--huy'] };
async function dongChay() {
    const hoi = buocNay().dong ?? CHUONG[tt.ch].dong;
    $('dong-chay').hidden = !hoi;
    if (!hoi || tt.nhanh) { return; }
    let d;
    try { d = await (await fetch('/thuc-hanh/dong-chay?' + new URLSearchParams(hoi))).json(); } catch { return; }
    const dat = (id, html) => { const o = $(id); if (o.innerHTML !== html && o.innerHTML !== '') { o.classList.remove('vua-doi'); void o.offsetWidth; o.classList.add('vua-doi'); } o.innerHTML = html; };
    dat('dc-mon', d.mon.length ? d.mon.map((m) => { const [chu, mau] = TT_MON[m.tt] || [m.tt, '--phu']; return `<div>${m.sl} × ${chuDam(m.ten)} <span class="vien" style="--mau:var(${mau})">${chu}</span></div>`; }).join('') : 'Chưa gọi món nào');
    dat('dc-tien', (d.tien ? `Phải thu ${tien(d.tien.phaiThu)}, đã thu ${tien(d.tien.daThu)}${d.tien.xong ? ' <span class="vien" style="--mau:var(--tien)">Hoàn tất</span>' : ''}<br>` : '') + (d.ket === null ? 'Chưa mở ca' : `Trong két: ${tien(d.ket)}`));
    dat('dc-kho', d.kho.map((k) => `<div>${k.ten.replace(' rang xay', '')}: còn ${new Intl.NumberFormat('vi-VN').format(k.ton / 1000)} ${k.donVi}${k.giu > 0 ? `, <b style="color:var(--kho)">đang giữ ${new Intl.NumberFormat('vi-VN').format(k.giu / 1000)} ${k.donVi}</b>` : ''}</div>`).join(''));
}

/* ---------- Đi từng bước ---------- */
async function goi(duong) {
    const tra = await fetch(duong, { method: 'POST', headers: { 'X-Thuc-Hanh': '1' } });
    const d = await tra.json().catch(() => ({}));
    if (!tra.ok) { throw new Error(d.loi || 'Bản thực hành chưa trả lời, hãy thử lại.'); }
    return d;
}
async function moChuong(ch, den = 0) {
    const phien = ++tt.phien;
    document.body.dataset.man = 'hoc';
    tt.ch = ch; tt.b = 0; tt.vai = null; tt.chuot = null; tt.muc = null; tt.cachTim = null;
    chuot.classList.remove('hien'); che.hidden = true; $('cho').hidden = false;
    veChuong();
    try {
        await tatMan();
        await goi('/thuc-hanh/chuong/' + (ch + 1));
        Object.keys(sessionStorage).filter((k) => k.startsWith('an-nam-')).forEach((k) => sessionStorage.removeItem(k));
        tt.dc = await (await fetch('/thuc-hanh/dia-chi')).json();
        const nhanhCu = tt.nhanh;
        for (let i = 0; i < den && phien <= tt.phien; i++) {
            tt.nhanh = true;
            await vao(ch, i);
            if (!CHUONG[ch].buoc[i].the && CHUONG[ch].buoc[i].kieu !== 'xem') { await lamHo(); }
        }
        tt.nhanh = nhanhCu;
        $('cho').hidden = true;
        await vao(ch, den);
    } catch (loi) { $('cho').hidden = true; nhac(loi.message); }
}
async function vao(ch, b) {
    const phien = ++tt.phien, buoc = CHUONG[ch].buoc[b];
    tt.ch = ch; tt.b = b; tt.xong = false; tt.daBam = false; tt.dangLam = false; tt.cachTim = null; tt.muc = null;
    che.hidden = true;
    if (window.speechSynthesis) { speechSynthesis.cancel(); }
    $('the').hidden = !buoc.the;
    if (buoc.the) {
        $('the').innerHTML = buoc.the; $('the').className = 'the ' + (buoc.lop || ''); tt.xong = true;
        veBang(); dongChay();
        return;
    }
    const doi = buoc.vai && buoc.vai !== tt.vai;
    const loai = (buoc.may || VAI[buoc.vai || tt.vai || 'khach'].may) === 'dt' ? 'dien-thoai' : 'may-tinh';
    veBang();
    if (doi) {
        const o = $('doi-vai');
        veVai(o.querySelector('.vai-hinh'), buoc.vai); o.querySelector('p').textContent = buoc.chuyen || VAI[buoc.vai].chuyen; o.hidden = tt.nhanh;
        const luc = Date.now();
        await tatMan();
        const d = VAI[buoc.vai].ma ? await goi('/thuc-hanh/vai/' + VAI[buoc.vai].ma) : { nha: '/' };
        tt.vai = buoc.vai; tt.chuot = null; chuot.classList.remove('hien');
        $('khung').dataset.loai = tt.loai = loai;
        await moTrang(giaTri(buoc.mo) || d.nha);
        if (!tt.nhanh) { await nghi(Math.max(0, 1500 - (Date.now() - luc))); }
        o.hidden = true;
    } else {
        $('khung').dataset.loai = tt.loai = loai;
        const duong = giaTri(buoc.mo);
        if (duong && man.contentWindow.location.pathname + man.contentWindow.location.search !== duong) { await moTrang(duong); }
    }
    if (phien !== tt.phien) { return; }
    tt.phong = 0; quay(null);
    dongChay();
    const cach = buoc.kieu === 'xem' ? buoc.nhin : buoc.cho;
    const m = cach ? await choMuc(cach, tt.nhanh ? 6000 : 9000) : null;
    if (phien !== tt.phien) { return; }
    if (cach && !m) { nhac('Chưa thấy chỗ này trên màn hình. Bấm **Làm lại chương** để bày lại từ đầu.'); return; }
    if (m) {
        m.scrollIntoView({ block: 'center', inline: 'nearest', behavior: tt.nhanh ? 'instant' : 'smooth' });
        chiVao(cach, m, buoc.kieu === 'xem' ? 'xem' : '', buoc.kieu === 'xem' ? '' : buoc.nhan || { go: 'Gõ vào đây', dien: 'Điền ở đây', chon: 'Chọn ở đây' }[buoc.kieu] || 'Bấm vào đây');
        if (!tt.nhanh) { setTimeout(() => { if (phien === tt.phien && (!tt.xong || buoc.kieu === 'xem')) { phongVao(tt.muc || m, buoc); } }, buoc.kieu === 'xem' ? 1300 : 850); }
    }
    if (buoc.kieu === 'xem') { tt.xong = true; veNut(); return; }
    theoDoi(phien);
}
function phongVao(m, buoc) { tt.phong = buoc.phong || (tt.loai === 'dien-thoai' ? 1 : buoc.kieu === 'xem' ? 1.1 : 1.4); quay(m, tt.phong); }

/* Người học tự bấm: chờ tới khi màn hình cho ra đúng kết quả. */
function nguoiBam(e) {
    const k = khoMan();
    if (e.clientX || e.clientY) { lanToa(Math.min(k.w, e.clientX), Math.min(k.h, e.clientY)); }
    if (tt.muc && (tt.muc.contains(e.target) || e.target.contains(tt.muc))) { tt.daBam = true; tt.lucBam = Date.now(); }
}
const datYeuCau = (b) => { try { return b.xong ? !!b.xong(trangTrong(), tt.dc) : tt.daBam; } catch { return false; } };
async function theoDoi(phien) {
    let daNhac = false;
    while (phien === tt.phien && !tt.xong) {
        await nghi(160);
        if (phien !== tt.phien || tt.xong || tt.dangTai || tt.dangLam || trangTrong()?.readyState !== 'complete') { continue; }
        if (tt.daBam && Date.now() - (tt.lucBam || 0) > 180 && datYeuCau(buocNay())) { ketThuc(); return; }
        if (!daNhac && tt.lucBam && Date.now() - tt.lucBam > 7000 && buocNay().kieu !== 'dien') { daNhac = true; nhac('Màn hình chưa ra kết quả như bài. Đọc dòng báo trên màn hình, hoặc bấm **Làm giúp mình**.'); }
    }
}
async function ketThuc() {
    const phien = tt.phien, b = buocNay();
    if (tt.xong) { return; }
    tt.xong = true; tt.lucBam = 0;
    dongChay();
    if (b.lien) { chiVao(null, null); if (!tt.tuChay && !tt.nhanh) { await nghi(450); if (phien === tt.phien) { tiep(); } } return; }
    $('buoc-kq').innerHTML = chuDam(giaTri(b.kq)); $('ket-qua').hidden = !b.kq; $('ket-qua').classList.toggle('chan', !!b.chan); nhac('');
    $('ket-qua').scrollIntoView({ block: 'nearest' });
    $('tien-do').style.width = ((tt.b + 1) / CHUONG[tt.ch].buoc.length * 100) + '%';
    veNut();
    if (tt.nhanh) { return; }
    tt.phong = 0; quay(null);
    const m = b.nhin ? await choMuc(b.nhin, 2500) : null;
    if (phien !== tt.phien) { return; }
    if (m) { m.scrollIntoView({ block: 'center', behavior: 'smooth' }); }
    chiVao(b.nhin, m, b.chan ? 'chan' : 'xong');
    if (m) { setTimeout(() => { if (phien === tt.phien) { tt.phong = b.phongKq || (tt.loai === 'dien-thoai' ? 1 : 1.2); quay(tt.muc || m, tt.phong); } }, 700); }
    if (!tt.tuChay) { $('nut-tiep').focus({ preventScroll: true }); }
}

/* Làm hộ: con chuột tự đi tới, bấm hoặc gõ từng chữ. */
function datChu(o, chu) {
    const lop = o.tagName === 'SELECT' ? 'HTMLSelectElement' : o.tagName === 'TEXTAREA' ? 'HTMLTextAreaElement' : 'HTMLInputElement';
    Object.getOwnPropertyDescriptor(o.ownerDocument.defaultView[lop].prototype, 'value').set.call(o, chu);
    o.dispatchEvent(new (o.ownerDocument.defaultView.Event)('input', { bubbles: true }));
}
async function toiVaBam(m, bamThat = true) {
    const giua = () => { const r = viTri(m); return [r.x + Math.min(r.w / 2, r.w - 6), r.y + r.h / 2]; };
    if (!tt.nhanh) { let [x, y] = giua(); await diChuot(x, y, 750); await nghi(300); [x, y] = giua(); lanToa(x, y); chuot.animate([{ scale: 1 }, { scale: .82 }, { scale: 1 }], 180); await nghi(90); }
    if (bamThat) { m.click(); }
}
async function dien(o, chu) {
    if (o.type === 'checkbox' || o.type === 'radio') { if (!o.checked) { await toiVaBam(o); } return; }
    await toiVaBam(o, false); o.focus({ preventScroll: true });
    if (o.tagName === 'SELECT') {
        const muc = [...o.options].find((c) => c.textContent.replace(/\s+/g, ' ').includes(chu));
        datChu(o, muc ? muc.value : chu);
    } else if (tt.nhanh || o.type === 'date' || o.type === 'datetime-local') { datChu(o, chu); } else {
        for (let i = 1; i <= chu.length; i++) { datChu(o, chu.slice(0, i)); await nghi(chu.length > 14 ? 38 : 75); }
    }
    o.dispatchEvent(new (o.ownerDocument.defaultView.Event)('change', { bubbles: true }));
    if (!tt.nhanh) { await nghi(220); }
}
async function lamHo() {
    const phien = tt.phien, b = buocNay();
    if (tt.xong || tt.dangLam) { return tt.xong; }
    tt.dangLam = true; veNut();
    try {
        const m = await choMuc(b.cho);
        if (phien !== tt.phien) { return false; }
        if (!m) { nhac('Chưa thấy chỗ này trên màn hình. Bấm **Làm lại chương** để bày lại từ đầu.'); return false; }
        m.scrollIntoView({ block: 'center', inline: 'nearest', behavior: tt.nhanh ? 'instant' : 'smooth' });
        if (!tt.nhanh) { await nghi(350); phongVao(m, b); await nghi(780); }
        if (phien !== tt.phien) { return false; }
        if (b.kieu === 'dien') {
            for (const [cach, chu] of giaTri(b.o)) { const o = await choMuc(cach, 3000); if (o) { if (!tt.nhanh) { o.scrollIntoView({ block: 'center', behavior: 'smooth' }); await nghi(160); } await dien(o, String(chu)); } }
        } else if (b.kieu === 'go' || b.kieu === 'chon') { await dien(m, String(giaTri(b.giaTri))); } else { await toiVaBam(m); }
        tt.daBam = true;
        await nghi(tt.nhanh ? 130 : 260);
        for (const het = Date.now() + 14000; Date.now() < het && phien === tt.phien;) {
            if (!tt.dangTai && trangTrong()?.readyState === 'complete' && datYeuCau(b)) { tt.dangLam = false; await ketThuc(); return true; }
            await nghi(110);
        }
        if (phien === tt.phien) { nhac('Màn hình chưa ra kết quả như bài. Bấm **Làm lại chương** để bày lại từ đầu.'); }
        return false;
    } finally { tt.dangLam = false; if (phien === tt.phien) { veNut(); } }
}
async function tiep() {
    const c = CHUONG[tt.ch];
    if (tt.b < c.buoc.length - 1) { await vao(tt.ch, tt.b + 1); return true; }
    ghiXong(tt.ch);
    if (tt.ch < CHUONG.length - 1) { await moChuong(tt.ch + 1); return true; }
    veDau();
    return false;
}
function veDau() { tt.phien++; tt.tuChay = false; document.body.dataset.man = 'mo-dau'; veChuong(); if (window.speechSynthesis) { speechSynthesis.cancel(); } }

/* Tự chạy cả bài như xem video, dừng lúc nào cũng được. */
const lucDoc = (chu) => Math.max(1100, chuTron(chu || '').length * 46);
async function tuChay() {
    tt.tuChay = true; veNut();
    while (tt.tuChay) {
        const phien = tt.phien, b = buocNay();
        const dung = () => !tt.tuChay || phien !== tt.phien;
        const daDoc = await docTo(b.ten + '. ' + (giaTri(b.lam) || ''));
        if (!daDoc) { await nghi(b.lien ? 900 : lucDoc(giaTri(b.lam)) * (b.the || b.kieu === 'xem' ? 1.15 : .75)); }
        if (dung()) { break; }
        if (!tt.xong && !(await lamHo())) { tt.tuChay = false; break; }
        if (!b.lien && !b.the && b.kieu !== 'xem') { if (!(await docTo(giaTri(b.kq)))) { await nghi(Math.max(1900, lucDoc(giaTri(b.kq)))); } } else { await nghi(300); }
        if (dung()) { break; }
        if (!(await tiep())) { break; }
        await nghi(500);
    }
    if (document.body.dataset.man === 'hoc') { veNut(); }
}

/* ---------- Nút bấm ---------- */
$('nut-tiep').addEventListener('click', () => tiep());
$('nut-giup').addEventListener('click', () => lamHo());
$('nut-chay').addEventListener('click', () => { if (tt.tuChay) { tt.tuChay = false; if (window.speechSynthesis) { speechSynthesis.cancel(); } veNut(); } else { tuChay(); } });
$('nut-lai').addEventListener('click', () => { tt.tuChay = false; moChuong(tt.ch); });
$('nut-lui').addEventListener('click', () => { tt.tuChay = false; if (tt.b > 0) { moChuong(tt.ch, tt.b - 1); } else { moChuong(tt.ch - 1, CHUONG[tt.ch - 1].buoc.length - 1); } });
$('tu-do').addEventListener('change', () => { che.hidden = $('tu-do').checked || !tt.muc; });
$('nut-tieng').addEventListener('click', () => { tt.tieng = !tt.tieng; $('nut-tieng').setAttribute('aria-pressed', tt.tieng); tiengBam(); });
$('nut-doc').addEventListener('click', () => { tt.doc = !tt.doc; $('nut-doc').setAttribute('aria-pressed', tt.doc); if (tt.doc) { docTo(buocNay().ten + '. ' + (giaTri(buocNay().lam) || '')); } else { speechSynthesis.cancel(); } });
$('ve-dau').addEventListener('click', veDau);
for (const id of ['chuong', 'muc-luc']) { $(id).addEventListener('click', (e) => { const n = e.target.closest('[data-ch]'); if (n) { tt.tuChay = false; moChuong(Number(n.dataset.ch)); } }); }
$('bat-dau').addEventListener('click', () => { const ds = daXong(), tiepTheo = CHUONG.findIndex((c, i) => !ds.includes(i)); moChuong(Math.max(0, tiepTheo)); });
$('xem-chay').addEventListener('click', async () => { await moChuong(0); tuChay(); });

/* Chạy nhanh mọi bước rồi báo bước nào hỏng: dùng để kiểm tra sau mỗi lần sửa web. */
window.thucHanh = { tt, vao, moChuong, lamHo, async chayThu(ds = CHUONG.map((c, i) => i)) {
    const bao = []; tt.nhanh = true; tt.tuChay = false;
    for (const ch of ds) {
        await moChuong(ch);
        for (let i = 0; i < CHUONG[ch].buoc.length; i++) {
            const b = CHUONG[ch].buoc[i];
            if (i > 0) { await vao(ch, i); }
            const thay = b.the || (b.kieu === 'xem' ? !b.nhin || !!tim(b.nhin) : await lamHo());
            const kq = !b.the && b.kieu !== 'xem' && b.nhin ? !!(await choMuc(b.nhin, 2500)) : true;
            bao.push({ ch: ch + 1, b: i + 1, ten: b.ten, dat: !!thay && kq, loi: !thay ? 'không làm được: ' + $('nhac').textContent : !kq ? 'không thấy chỗ kết quả' : '', o: man.contentWindow.location.pathname });
            if (!thay) { break; }
        }
    }
    tt.nhanh = false;
    return bao;
} };
veChuong();
})();
