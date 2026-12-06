@extends('layouts.metis')
@section('title', 'Bàn & mã QR · '.$shop['shop_name'])
@section('topbar', 'Bàn & mã QR')
@section('content')
<x-page-header title="Bàn & mã QR" subtitle="Thêm bàn, tải mã QR để in và dán tại bàn, tạm ngừng hoặc xóa bàn.">
    @if($tables->isNotEmpty())
    <div class="dropdown">
        <button class="btn btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" data-bulk-label><i class="bi bi-qr-code me-1"></i> Tải tất cả mã QR</button>
        <ul class="dropdown-menu dropdown-menu-end">
            <li><button class="dropdown-item" type="button" data-qr-bulk="cards" data-qr-scope="all"><i class="bi bi-file-earmark-pdf me-2"></i>PDF · mỗi thẻ một trang (63 × 88 mm)</button></li>
            <li><button class="dropdown-item" type="button" data-qr-bulk="a4" data-qr-scope="all"><i class="bi bi-grid-3x3 me-2"></i>PDF · khổ A4, 9 thẻ/trang để tự cắt</button></li>
        </ul>
    </div>
    @endif
    <button class="btn btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#manage-areas" aria-expanded="false" aria-controls="manage-areas"><i class="bi bi-map me-1"></i> Khu vực ({{ $areas->count() }})</button>
    <button class="btn btn-primary" type="button" data-bs-toggle="collapse" data-bs-target="#add-table" aria-expanded="{{ $errors->any() ? 'true' : 'false' }}" aria-controls="add-table"><i class="bi bi-plus-lg me-1"></i> Thêm bàn</button>
</x-page-header>

@if(\App\Support\TableQrCard::isLocalOnly())
<div class="alert alert-warning d-flex gap-2 align-items-start" role="alert">
    <i class="bi bi-wifi-off fs-5"></i>
    <div><strong>Mã QR đang trỏ tới {{ \App\Support\ShopNetwork::guestBase()['url'] }}</strong>, chỉ máy này mở được, điện thoại quét sẽ không vào được.
    Vào <a href="{{ route('admin.settings') }}#network">Cấu hình quán › Mạng nội bộ & mã QR</a> để xem IP máy và chọn địa chỉ, rồi tải lại mã QR.</div>
</div>
@else
<div class="alert alert-light border d-flex gap-2 align-items-center small py-2" role="status">
    <i class="bi bi-wifi"></i>
    <span>Mã QR mở menu tại <strong>{{ \App\Support\ShopNetwork::guestBase()['url'] }}</strong>. Điện thoại cần bắt cùng Wi-Fi của quán. <a href="{{ route('admin.settings') }}#network">Đổi</a></span>
</div>
@endif

<div class="collapse {{ $errors->any() ? 'show' : '' }}" id="add-table">
    <div class="card mb-4">
        <div class="card-header"><h2 class="h6 mb-0">Thêm bàn mới</h2></div>
        <div class="card-body">
            <form method="post" action="/admin/tables" class="row g-2 align-items-end">@csrf
                <div class="col-sm-4"><label class="form-label" for="table-name">Tên bàn</label><input class="form-control" id="table-name" name="name" maxlength="40" value="{{ old('name') }}" placeholder="Bàn 01" required></div>
                <div class="col-sm-4"><label class="form-label" for="table-area">Khu vực</label><select class="form-select" id="table-area" name="area_id"><option value="">Chưa xếp khu vực</option>@foreach($areas as $area)<option value="{{ $area->id }}" @selected(old('area_id') == $area->id)>{{ $area->name }}</option>@endforeach</select></div>
                <div class="col-sm-2"><label class="form-label" for="table-capacity">Số chỗ</label><input class="form-control" id="table-capacity" name="capacity" type="number" min="1" max="100" value="{{ old('capacity') }}"></div>
                <div class="col-sm-2 d-grid"><button class="btn btn-primary">Lưu bàn</button></div>
            </form>
        </div>
    </div>
</div>

<div class="collapse" id="manage-areas">
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0"><i class="bi bi-map me-2"></i>Khu vực</h2>
        <span class="badge text-bg-light border">{{ $areas->count() }} khu vực</span>
    </div>
    <div class="card-body">
        <form method="post" action="{{ route('admin.areas.store') }}" class="row g-2 align-items-end mb-3">@csrf
            <div class="col-md-4"><label class="form-label small" for="area-name">Tên khu vực</label><input class="form-control form-control-sm" id="area-name" name="name" maxlength="80" required placeholder="Ví dụ: Sân vườn"></div>
            <div class="col-md-6"><label class="form-label small" for="area-description">Mô tả ngắn</label><input class="form-control form-control-sm" id="area-description" name="description" maxlength="160" placeholder="Ngoài trời, cho phép hút thuốc…"></div>
            <div class="col-md-2 d-grid"><button class="btn btn-sm btn-primary">Thêm khu vực</button></div>
        </form>
        <div class="row g-2">
            @foreach($areas as $area)
            @php $areaTableCount = $tables->where('area_id', $area->id)->count(); @endphp
            <div class="col-md-6 col-xl-4">
                <form method="post" action="{{ route('admin.areas.update', $area->id) }}" class="border rounded p-2 h-100">@csrf
                    <div class="d-flex gap-2 mb-2">
                        <input class="form-control form-control-sm" name="name" maxlength="80" value="{{ $area->name }}" required aria-label="Tên khu vực">
                        <input class="form-control form-control-sm" style="max-width:4.5rem" name="sort_order" type="number" min="0" max="1000" value="{{ $area->sort_order }}" aria-label="Thứ tự" title="Thứ tự hiển thị">
                    </div>
                    <input class="form-control form-control-sm mb-2" name="description" maxlength="160" value="{{ $area->description }}" placeholder="Mô tả" aria-label="Mô tả khu vực">
                    <div class="d-flex justify-content-between align-items-center">
                        <small class="text-muted">{{ $areaTableCount }} bàn</small>
                        <span class="d-flex gap-1">
                            <button class="btn btn-sm btn-outline-primary">Lưu</button>
                            <button class="btn btn-sm btn-outline-danger" formaction="{{ route('admin.areas.delete', $area->id) }}" @disabled($areaTableCount > 0) title="{{ $areaTableCount > 0 ? 'Chuyển hết bàn sang khu vực khác trước khi xóa' : 'Xóa khu vực' }}" onclick="return confirm('Xóa khu vực {{ $area->name }}?')">Xóa</button>
                        </span>
                    </div>
                </form>
            </div>
            @endforeach
        </div>
    </div>
</div>
</div>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Danh sách bàn</h2>
        <span class="badge text-bg-light border">{{ $tables->count() }} bàn</span>
    </div>
    @if($tables->isEmpty())
        <div class="card-body"><div class="empty-state"><i class="bi bi-grid-3x3-gap"></i><strong>Chưa có bàn</strong><span>Bấm “Thêm bàn” để tạo bàn đầu tiên và mã QR của bàn.</span></div></div>
    @else
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th class="ps-3">Bàn</th><th>Khu vực</th><th>Số chỗ</th><th>Mã QR</th><th>Trạng thái</th><th class="text-end pe-3">Thao tác</th></tr></thead>
            <tbody>
            @foreach($areas->concat([(object) ['id' => null, 'name' => 'Chưa xếp khu vực']]) as $areaGroup)
            @php $areaTables = $tables->where('area_id', $areaGroup->id); @endphp
            @continue($areaTables->isEmpty())
            <tr class="group-row"><th colspan="6" class="ps-3">
                <div class="d-flex justify-content-between align-items-center gap-2">
                    <span>{{ $areaGroup->name }} · {{ $areaTables->count() }} bàn</span>
                    <span class="dropdown">
                        <button class="btn btn-sm btn-link text-decoration-none p-0 fw-semibold dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" data-bulk-label><i class="bi bi-download me-1"></i>QR khu này</button>
                        <ul class="dropdown-menu dropdown-menu-end">
                            <li><button class="dropdown-item" type="button" data-qr-bulk="cards" data-qr-scope="{{ $areaGroup->id ?? 'none' }}"><i class="bi bi-file-earmark-pdf me-2"></i>PDF · mỗi thẻ một trang</button></li>
                            <li><button class="dropdown-item" type="button" data-qr-bulk="a4" data-qr-scope="{{ $areaGroup->id ?? 'none' }}"><i class="bi bi-grid-3x3 me-2"></i>PDF · khổ A4, 9 thẻ/trang</button></li>
                        </ul>
                    </span>
                </div>
            </th></tr>
            @foreach($areaTables as $table)
                @php $isServing = in_array($table->id, $tableIdsWithOpenSession, true); @endphp
                <tr>
                    <td class="ps-3">
                        <span class="fw-semibold">{{ $table->name }}</span>
                        @if($table->is_demo)<span class="badge bg-warning-subtle text-warning-emphasis ms-1">Mẫu</span>@endif
                    </td>
                    <td>{{ $table->area ?: '—' }}</td>
                    <td>{{ $table->capacity ?: '—' }}</td>
                    <td>
                        <button class="btn btn-sm btn-light" type="button" data-qr-open data-qr-table data-qr-url="{{ route('admin.tableQr', $table->id) }}" data-qr-name="{{ $table->name }}" data-qr-area="{{ $table->area_id ?? 'none' }}" data-qr-link="{{ \App\Support\TableQrCard::menuUrl($table->qr_token) }}"><i class="bi bi-qr-code me-1"></i>Mã QR</button>
                        <a class="btn btn-sm btn-link" target="_blank" href="{{ \App\Support\TableQrCard::menuUrl($table->qr_token) }}" title="Mở menu khách"><i class="bi bi-box-arrow-up-right"></i></a>
                    </td>
                    <td>
                        @if($isServing)
                            <span class="badge bg-warning-subtle text-warning-emphasis">Đang phục vụ</span>
                        @else
                            <span class="badge {{ $table->active ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' }}">{{ $table->active ? 'Đang dùng' : 'Tạm ngừng' }}</span>
                        @endif
                    </td>
                    <td class="pe-3">
                        <div class="d-flex justify-content-end align-items-center gap-1">
                            <button class="btn btn-sm btn-light text-nowrap" type="button" data-bs-toggle="collapse" data-bs-target="#edit-table-{{ $table->id }}" aria-expanded="false" aria-controls="edit-table-{{ $table->id }}"><i class="bi bi-pencil"></i> Sửa</button>
                            <div class="dropdown">
                                <button class="btn btn-sm btn-light" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Thao tác khác cho {{ $table->name }}"><i class="bi bi-three-dots"></i></button>
                                <ul class="dropdown-menu dropdown-menu-end">
                                    <li>
                                        @if($isServing && $table->active)
                                            <span class="dropdown-item disabled" title="Bàn đang phục vụ, chưa thể tạm ngừng"><i class="bi bi-pause-circle me-2"></i>Tạm ngừng (đang phục vụ)</span>
                                        @else
                                            <form method="post" action="/admin/tables/{{ $table->id }}/toggle">@csrf <button class="dropdown-item"><i class="bi {{ $table->active ? 'bi-pause-circle' : 'bi-play-circle' }} me-2"></i>{{ $table->active ? 'Tạm ngừng' : 'Bật lại' }}</button></form>
                                        @endif
                                    </li>
                                    <li><form method="post" action="{{ route('admin.tables.regenerate-qr', $table->id) }}" onsubmit="return confirm('Thu hồi QR cũ và cấp QR mới cho bàn này?')">@csrf<button class="dropdown-item" @disabled($isServing)>Cấp lại mã QR</button></form></li>
                                    <li><hr class="dropdown-divider"></li>
                                    <li>
                                        @if($isServing)
                                            <span class="dropdown-item disabled" title="Hãy kết thúc phiên phục vụ trước"><i class="bi bi-trash me-2"></i>Xóa · Hãy kết thúc phiên phục vụ trước</span>
                                        @else
                                            <form method="post" action="{{ route('admin.tables.delete', $table->id) }}" onsubmit="return confirm('Xóa bàn này khỏi danh sách? Mã QR sẽ ngừng hoạt động; lịch sử đơn vẫn được lưu.')">@csrf <button type="submit" class="dropdown-item text-danger" aria-label="Xóa {{ $table->name }}"><i class="bi bi-trash me-2"></i>Xóa bàn</button></form>
                                        @endif
                                    </li>
                                </ul>
                            </div>
                        </div>
                    </td>
                </tr>
                <tr class="collapse" id="edit-table-{{ $table->id }}">
                    <td colspan="6" class="bg-body-tertiary px-3">
                        <form method="post" action="{{ route('admin.tables.update', $table->id) }}" class="row g-2 align-items-end my-1">@csrf
                            <div class="col-sm-4"><label class="form-label small" for="edit-name-{{ $table->id }}">Tên bàn</label><input class="form-control form-control-sm" id="edit-name-{{ $table->id }}" name="name" maxlength="40" value="{{ $table->name }}" required></div>
                            <div class="col-sm-4"><label class="form-label small" for="edit-area-{{ $table->id }}">Khu vực</label><select class="form-select form-select-sm" id="edit-area-{{ $table->id }}" name="area_id"><option value="">Chưa xếp khu vực</option>@foreach($areas as $area)<option value="{{ $area->id }}" @selected($table->area_id == $area->id)>{{ $area->name }}</option>@endforeach</select></div>
                            <div class="col-sm-2"><label class="form-label small" for="edit-capacity-{{ $table->id }}">Số chỗ</label><input class="form-control form-control-sm" id="edit-capacity-{{ $table->id }}" name="capacity" type="number" min="1" max="100" value="{{ $table->capacity }}"></div>
                            <div class="col-sm-2 d-grid"><button class="btn btn-sm btn-primary">Lưu</button></div>
                        </form>
                    </td>
                </tr>
            @endforeach
            @endforeach
            </tbody>
        </table>
    </div>
    @endif
</div>
<dialog class="pick-dialog qr-dialog" id="qr-dialog" aria-labelledby="qr-dialog-title">
    <div class="pick-form">
        <header class="pick-head">
            <span class="pick-thumb"><i class="bi bi-qr-code"></i></span>
            <div class="min-w-0"><h2 id="qr-dialog-title">Mã QR</h2><span class="pick-base">Thẻ cỡ lá bài 63 × 88 mm, in và dựng tại bàn</span></div>
            <button type="button" class="pick-close" data-qr-close aria-label="Đóng"><i class="bi bi-x-lg"></i></button>
        </header>
        <div class="qr-dialog-body">
            <div class="qr-preview"><img id="qr-preview" alt="Xem trước thẻ QR" width="630" height="880"></div>
            <div class="qr-actions">
                <button class="qr-action is-primary" type="button" data-qr-download="pdf"><i class="bi bi-file-earmark-pdf"></i><span><strong>Tải PDF</strong><small>Đúng cỡ thẻ 63 × 88 mm, in là dùng</small></span></button>
                <button class="qr-action" type="button" data-qr-download="png"><i class="bi bi-file-earmark-image"></i><span><strong>Tải ảnh PNG</strong><small>Ảnh nét cao, gửi in hoặc đăng mạng</small></span></button>
                <a class="qr-action" id="qr-svg" download><i class="bi bi-vector-pen"></i><span><strong>Tải SVG</strong><small>File vector cho nhà in</small></span></a>
                <div class="qr-link">
                    <label class="form-label small mb-1" for="qr-link">Đường dẫn menu của bàn</label>
                    <div class="input-group input-group-sm">
                        <input class="form-control" id="qr-link" readonly>
                        <button class="btn btn-outline-secondary" type="button" data-qr-copy title="Chép đường dẫn"><i class="bi bi-copy"></i></button>
                        <a class="btn btn-outline-secondary" id="qr-open-menu" target="_blank" title="Mở menu khách"><i class="bi bi-box-arrow-up-right"></i></a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</dialog>

@push('head')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const MM = 72 / 25.4;
    const CARD_W = 63 * MM, CARD_H = 88 * MM;
    const dialog = document.getElementById('qr-dialog');
    let current = null;

    const fileSlug = (text) => text.normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/đ/g, 'd').replace(/Đ/g, 'D').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'ban';
    const save = (blob, name) => { const link = document.createElement('a'); link.href = URL.createObjectURL(blob); link.download = name; document.body.append(link); link.click(); link.remove(); setTimeout(() => URL.revokeObjectURL(link.href), 4000); };

    const cardCanvas = async (url, scale = 2.4) => {
        const svg = await (await fetch(url, { credentials: 'same-origin' })).text();
        const objectUrl = URL.createObjectURL(new Blob([svg], { type: 'image/svg+xml' }));
        try {
            const image = new Image();
            image.src = objectUrl;
            await image.decode();
            const canvas = document.createElement('canvas');
            canvas.width = Math.round(630 * scale); canvas.height = Math.round(880 * scale);
            const context = canvas.getContext('2d');
            context.fillStyle = '#ffffff'; context.fillRect(0, 0, canvas.width, canvas.height);
            context.drawImage(image, 0, 0, canvas.width, canvas.height);
            return canvas;
        } finally {
            URL.revokeObjectURL(objectUrl);
        }
    };
    const jpegOf = async (canvas) => new Uint8Array(await (await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.93))).arrayBuffer());

    /* Minimal PDF writer: each page holds JPEG cards placed in points, plus optional thin cut guides. */
    const buildPdf = (pages, pageW, pageH) => {
        const encoder = new TextEncoder(); const chunks = []; const offsets = []; let length = 0;
        const push = (data) => { const bytes = typeof data === 'string' ? encoder.encode(data) : data; chunks.push(bytes); length += bytes.length; };
        const n = (value) => value.toFixed(2);
        let nextId = 3;
        const plan = pages.map((page) => ({ ...page, pageId: nextId++, contentId: nextId++, imageIds: page.cards.map(() => nextId++) }));
        const object = (id, head, stream) => {
            offsets[id] = length;
            push(id + ' 0 obj\n' + head);
            if (stream) { push('\nstream\n'); push(stream); push('\nendstream'); }
            push('\nendobj\n');
        };
        push('%PDF-1.4\n%âãÏÓ\n');
        object(1, '<< /Type /Catalog /Pages 2 0 R >>');
        object(2, '<< /Type /Pages /Kids [' + plan.map((page) => page.pageId + ' 0 R').join(' ') + '] /Count ' + plan.length + ' >>');
        plan.forEach((page) => {
            const xobjects = page.imageIds.map((id, index) => '/Im' + index + ' ' + id + ' 0 R').join(' ');
            object(page.pageId, '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' + n(pageW) + ' ' + n(pageH) + '] /Resources << /XObject << ' + xobjects + ' >> >> /Contents ' + page.contentId + ' 0 R >>');
            let content = page.cards.map((card, index) => 'q ' + n(card.w) + ' 0 0 ' + n(card.h) + ' ' + n(card.x) + ' ' + n(card.y) + ' cm /Im' + index + ' Do Q').join('\n');
            if (page.guides) { content += '\n0.78 G 0.35 w ' + page.cards.map((card) => n(card.x) + ' ' + n(card.y) + ' ' + n(card.w) + ' ' + n(card.h) + ' re S').join(' '); }
            const stream = encoder.encode(content);
            object(page.contentId, '<< /Length ' + stream.length + ' >>', stream);
            page.cards.forEach((card, index) => object(page.imageIds[index], '<< /Type /XObject /Subtype /Image /Width ' + card.pixelW + ' /Height ' + card.pixelH + ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' + card.jpeg.length + ' >>', card.jpeg));
        });
        const xref = length;
        let table = 'xref\n0 ' + nextId + '\n0000000000 65535 f \n';
        for (let id = 1; id < nextId; id++) { table += String(offsets[id]).padStart(10, '0') + ' 00000 n \n'; }
        push(table + 'trailer\n<< /Size ' + nextId + ' /Root 1 0 R >>\nstartxref\n' + xref + '\n%%EOF');
        return new Blob(chunks, { type: 'application/pdf' });
    };
    const cardEntry = async (url) => { const canvas = await cardCanvas(url); return { jpeg: await jpegOf(canvas), pixelW: canvas.width, pixelH: canvas.height }; };
    const cardsPdf = (entries) => buildPdf(entries.map((entry) => ({ cards: [{ ...entry, x: 0, y: 0, w: CARD_W, h: CARD_H }] })), CARD_W, CARD_H);
    const sheetPdf = (entries) => {
        const pageW = 210 * MM, pageH = 297 * MM, left = (pageW - CARD_W * 3) / 2, top = (pageH - CARD_H * 3) / 2;
        const pages = [];
        for (let start = 0; start < entries.length; start += 9) {
            pages.push({ guides: true, cards: entries.slice(start, start + 9).map((entry, index) => ({ ...entry, w: CARD_W, h: CARD_H, x: left + (index % 3) * CARD_W, y: pageH - top - (Math.floor(index / 3) + 1) * CARD_H })) });
        }
        return buildPdf(pages, pageW, pageH);
    };

    document.addEventListener('click', async (event) => {
        const opener = event.target.closest('[data-qr-open]');
        if (opener) {
            current = { url: opener.dataset.qrUrl, name: opener.dataset.qrName, link: opener.dataset.qrLink };
            document.getElementById('qr-dialog-title').textContent = 'Mã QR · ' + current.name;
            document.getElementById('qr-preview').src = current.url;
            document.getElementById('qr-link').value = current.link;
            document.getElementById('qr-open-menu').href = current.link;
            const svgLink = document.getElementById('qr-svg');
            svgLink.href = current.url; svgLink.download = 'qr-' + fileSlug(current.name) + '.svg';
            dialog.showModal();
            return;
        }
        if (event.target.closest('[data-qr-close]') || event.target === dialog) { dialog.close(); return; }
        if (event.target.closest('[data-qr-copy]')) {
            await navigator.clipboard?.writeText(current.link);
            const button = event.target.closest('[data-qr-copy]'); button.innerHTML = '<i class="bi bi-check2"></i>'; setTimeout(() => { button.innerHTML = '<i class="bi bi-copy"></i>'; }, 1500);
            return;
        }
        const download = event.target.closest('[data-qr-download]');
        if (download && current) {
            const label = download.querySelector('strong'); const original = label.textContent;
            download.disabled = true; label.textContent = 'Đang tạo…';
            try {
                if (download.dataset.qrDownload === 'png') {
                    const canvas = await cardCanvas(current.url, 4);
                    save(await new Promise((resolve) => canvas.toBlob(resolve, 'image/png')), 'qr-' + fileSlug(current.name) + '.png');
                } else {
                    save(cardsPdf([await cardEntry(current.url)]), 'qr-' + fileSlug(current.name) + '.pdf');
                }
            } catch (error) {
                alert('Không tạo được file. Hãy thử lại hoặc tải SVG.');
            } finally {
                download.disabled = false; label.textContent = original;
            }
            return;
        }
        const bulk = event.target.closest('[data-qr-bulk]');
        if (bulk) {
            const scope = bulk.dataset.qrScope;
            const tables = [...document.querySelectorAll('[data-qr-table]')].filter((row) => scope === 'all' || row.dataset.qrArea === scope);
            const toggle = bulk.closest('.dropdown').querySelector('[data-bulk-label]');
            const original = toggle.innerHTML;
            toggle.disabled = true;
            try {
                const entries = [];
                for (const [index, row] of tables.entries()) {
                    toggle.textContent = 'Đang tạo ' + (index + 1) + '/' + tables.length + '…';
                    entries.push(await cardEntry(row.dataset.qrUrl));
                }
                const name = scope === 'all' ? 'tat-ca' : fileSlug(bulk.closest('tr').querySelector('span').textContent.split('·')[0]);
                save(bulk.dataset.qrBulk === 'a4' ? sheetPdf(entries) : cardsPdf(entries), 'qr-' + name + (bulk.dataset.qrBulk === 'a4' ? '-a4' : '-the') + '.pdf');
            } catch (error) {
                alert('Không tạo được file PDF. Hãy thử lại.');
            } finally {
                toggle.disabled = false; toggle.innerHTML = original;
            }
        }
    });
});
</script>
@endpush
@endsection
