@extends('layouts.metis')
@section('title', $asset->code.' · Tài sản · '.$shop['shop_name'])
@section('topbar', 'Quản lý tài sản và thiết bị')

@php($vnd = fn ($amount) => \App\Domains\Shared\MoneyService::formatVnd((int) $amount))
@php($isDisposed = $asset->status === 'disposed')

@section('content')
<x-page-header :title="$asset->code.' · '.$asset->name" :subtitle="$asset->group_label.' · '.$asset->category_label.' · '.$asset->status_label" />

<p><a href="{{ route('d11.index') }}">&larr; Danh sách tài sản</a></p>

<div class="row g-3 mb-4">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Thông tin tài sản</h2></div>
            <div class="card-body">
                <dl class="row mb-0 small">
                    <dt class="col-5">Mã tài sản</dt><dd class="col-7">{{ $asset->code }}</dd>
                    <dt class="col-5">Danh mục</dt><dd class="col-7">{{ $asset->category_label }}</dd>
                    <dt class="col-5">Số lượng</dt><dd class="col-7">{{ $asset->quantity }}</dd>
                    <dt class="col-5">Ngày mua</dt><dd class="col-7">{{ \App\Support\VnDate::show($asset->acquired_on) }}</dd>
                    <dt class="col-5">Tình trạng</dt><dd class="col-7"><span class="badge bg-secondary-subtle text-secondary-emphasis">{{ $asset->status_label }}</span></dd>
                    <dt class="col-5">Hãng / model</dt><dd class="col-7">{{ $asset->model ?? '—' }}</dd>
                    <dt class="col-5">Số sê-ri</dt><dd class="col-7">{{ $asset->serial_number ?? '—' }}</dd>
                    <dt class="col-5">Vị trí đặt</dt><dd class="col-7">{{ $asset->location ?? '—' }}</dd>
                    <dt class="col-5">Mã thiết bị POS</dt><dd class="col-7">{{ $asset->device_code ?? '—' }}</dd>
                    <dt class="col-5">Trạm / két POS</dt><dd class="col-7">{{ $asset->pos_station ?? '—' }}</dd>
                    <dt class="col-5">Số chứng từ mua</dt><dd class="col-7">{{ $asset->document_ref ?? '—' }}</dd>
                    <dt class="col-5">Đưa vào sử dụng</dt><dd class="col-7">{{ $asset->in_service_on ? \App\Support\VnDate::show($asset->in_service_on) : 'Chưa ghi (tính từ ngày mua)' }}</dd>
                    <dt class="col-5">Nhà cung cấp bảo hành</dt><dd class="col-7">{{ $asset->warranty_supplier_name ?? '—' }}</dd>
                    <dt class="col-5">Bảo hành đến</dt><dd class="col-7">{{ $asset->warranty_until ? \App\Support\VnDate::show($asset->warranty_until) : '—' }} @include('admin.d11.warranty-badge')</dd>
                    <dt class="col-5">Nơi / điều kiện bảo hành</dt><dd class="col-7">{{ $asset->warranty_terms ?? '—' }}</dd>
                    <dt class="col-5">Chu kỳ bảo trì</dt><dd class="col-7">{{ $asset->maintenance_interval_days ? 'Mỗi '.$asset->maintenance_interval_days.' ngày' : '—' }}</dd>
                    <dt class="col-5">Thông số / phụ kiện</dt>
                    <dd class="col-7">
                        @if($asset->specs_lines === [])
                            —
                        @else
                            <ul class="mb-0 ps-3">@foreach($asset->specs_lines as $line)<li>{{ $line }}</li>@endforeach</ul>
                        @endif
                    </dd>
                    <dt class="col-5">Ghi chú</dt><dd class="col-7">{{ $asset->note ?? '—' }}</dd>
                    @if($withCost)
                        <dt class="col-5">Nguyên giá</dt><dd class="col-7">{{ $vnd($asset->cost) }}</dd>
                        <dt class="col-5">Chi phí liên quan</dt><dd class="col-7">{{ $vnd($asset->related_cost) }}</dd>
                        <dt class="col-5">Giá trị thu hồi ước tính</dt><dd class="col-7">{{ $vnd($asset->residual_value) }}</dd>
                        <dt class="col-5">Phiếu chi mua</dt><dd class="col-7">{{ $asset->purchase_voucher_id ? 'Đã ghi (phiếu #'.$asset->purchase_voucher_id.')' : 'Chưa ghi' }}</dd>
                    @endif
                </dl>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        @if($withCost)
            <div class="card h-100">
                <div class="card-header"><h2 class="h6 mb-0">Khấu hao</h2></div>
                <div class="card-body small">
                    <dl class="row mb-0">
                        <dt class="col-6">Phương pháp</dt><dd class="col-6">{{ $asset->depreciation['method_label'] }}</dd>
                        <dt class="col-6">Thời gian khấu hao</dt><dd class="col-6">{{ $asset->depreciation['months'] }} tháng (đến {{ \App\Support\VnDate::show($asset->depreciation['ends_on']) }})</dd>
                        <dt class="col-6">Giá trị khấu hao</dt><dd class="col-6">{{ $vnd($asset->depreciation['depreciable']) }}</dd>
                        <dt class="col-6">Mức hằng tháng</dt><dd class="col-6">{{ $vnd($asset->depreciation['monthly']) }}</dd>
                        <dt class="col-6">Đã khấu hao</dt><dd class="col-6">{{ $asset->depreciation['months_elapsed'] }} tháng · {{ $vnd($asset->depreciation['accumulated']) }}</dd>
                        <dt class="col-6">Giá trị còn lại ({{ \App\Support\VnDate::show($asset->depreciation['as_of']) }})</dt><dd class="col-6 fw-semibold">{{ $vnd($asset->depreciation['book_value']) }}</dd>
                    </dl>
                </div>
            </div>
        @else
            <div class="card h-100"><div class="card-body text-muted small">Nguyên giá, chi phí và khấu hao chỉ hiển thị cho Chủ quán và Kế toán.</div></div>
        @endif
    </div>
</div>

@unless($isDisposed)
<div class="row g-3 mb-4">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Sửa thông tin</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('d11.assets.update', $asset->id) }}" class="row g-2">
                    @csrf
                    <div class="col-md-6"><label class="form-label small" for="edit-name">Tên</label><input class="form-control form-control-sm" id="edit-name" name="name" value="{{ $asset->name }}" maxlength="120" required></div>
                    <div class="col-md-6">
                        <label class="form-label small" for="edit-category">Danh mục</label>
                        <select class="form-select form-select-sm" id="edit-category" name="category">
                            @foreach($categories as $code => $category)<option value="{{ $code }}" @selected($asset->category === $code)>{{ $category['label'] }}</option>@endforeach
                        </select>
                    </div>
                    <div class="col-md-4"><label class="form-label small" for="edit-acquired">Ngày mua</label><input class="form-control form-control-sm" id="edit-acquired" type="date" name="acquired_on" value="{{ $asset->acquired_on }}" required></div>
                    <div class="col-md-3"><label class="form-label small" for="edit-qty">Số lượng</label><input class="form-control form-control-sm" id="edit-qty" type="number" min="1" name="quantity" value="{{ $asset->quantity }}" required></div>
                    <div class="col-md-5"><label class="form-label small" for="edit-note">Ghi chú</label><input class="form-control form-control-sm" id="edit-note" name="note" value="{{ $asset->note }}" maxlength="255"></div>
                    @include('admin.d11.detail-fields', ['prefix' => 'edit', 'size' => '-sm'])
                    <div class="col-12"><button class="btn btn-sm btn-outline-primary" type="submit">Lưu thông tin</button></div>
                </form>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Đổi tình trạng sử dụng</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('d11.assets.status', $asset->id) }}" class="row g-2">
                    @csrf
                    <div class="col-md-5">
                        <select class="form-select form-select-sm" name="status" aria-label="Tình trạng mới">
                            @foreach($manualStatuses as $code)<option value="{{ $code }}" @disabled($asset->status === $code)>{{ $statuses[$code] }}</option>@endforeach
                        </select>
                    </div>
                    <div class="col-md-7"><input class="form-control form-control-sm" name="reason" maxlength="255" required placeholder="Lý do (bắt buộc)" aria-label="Lý do"></div>
                    <div class="col-12"><button class="btn btn-sm btn-outline-secondary" type="submit">Đổi tình trạng</button></div>
                </form>
            </div>
        </div>
    </div>
</div>
@endunless

<div class="card mb-4">
    <div class="card-header"><h2 class="h6 mb-0">Bảo trì, vệ sinh &amp; sửa chữa</h2></div>
    @unless($isDisposed)
        <div class="card-body border-bottom">
            <form method="post" action="{{ route('d11.maintenances.store', $asset->id) }}" class="row g-2 align-items-end">
                @csrf
                <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <div class="col-md-2">
                    <label class="form-label small" for="m-kind">Loại</label>
                    <select class="form-select form-select-sm" id="m-kind" name="kind">
                        @foreach($kinds as $code => $label)<option value="{{ $code }}">{{ $label }}</option>@endforeach
                    </select>
                </div>
                <div class="col-md-2"><label class="form-label small" for="m-date">Ngày hẹn / ngày báo</label><input class="form-control form-control-sm" id="m-date" type="date" name="scheduled_on" value="{{ now()->toDateString() }}" required></div>
                <div class="col-md-2">
                    <label class="form-label small" for="m-assignee">Người phụ trách</label>
                    <select class="form-select form-select-sm" id="m-assignee" name="performed_by">
                        <option value="">— Chưa phân công —</option>
                        @foreach($staff as $user)<option value="{{ $user->id }}">{{ $user->name }}</option>@endforeach
                    </select>
                </div>
                <div class="col-md-2"><label class="form-label small" for="m-vendor">Đơn vị sửa / bảo trì</label><input class="form-control form-control-sm" id="m-vendor" name="vendor_name" maxlength="120" placeholder="Ví dụ: Kỹ thuật hãng"></div>
                <div class="col-md-2"><label class="form-label small" for="m-note">Nội dung / sự cố</label><input class="form-control form-control-sm" id="m-note" name="note" maxlength="255"></div>
                <div class="col-md-2"><button class="btn btn-sm btn-primary w-100" type="submit">Ghi lịch</button></div>
            </form>
        </div>
    @endunless
    @if($maintenances->isEmpty())
        <div class="card-body text-center text-muted py-4"><strong>Chưa có dữ liệu</strong><div class="small">Chưa có lịch bảo trì hay sửa chữa nào.</div></div>
    @else
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th class="ps-3">#</th><th>Loại</th><th>Ngày hẹn</th><th>Hoàn thành</th><th>Phụ trách</th><th>Nội dung / xử lý</th>@if($withCost)<th class="text-end">Chi phí</th>@endif<th>Trạng thái</th><th class="pe-3">Thao tác</th></tr></thead>
                <tbody>
                @foreach($maintenances as $m)
                    <tr>
                        <td class="ps-3">#{{ $m->id }}</td>
                        <td>{{ $m->kind_label }}</td>
                        <td>{{ \App\Support\VnDate::show($m->scheduled_on ?? null) }}</td>
                        <td>{{ \App\Support\VnDate::show($m->completed_on ?? null) }}</td>
                        <td>{{ $m->assignee_name ?? '—' }}</td>
                        <td class="small">
                            @if($m->note)<div>{{ $m->note }}</div>@endif
                            @if($m->vendor_name)<div class="text-muted">Đơn vị: {{ $m->vendor_name }}</div>@endif
                            @if($m->work_done)<div class="text-success">Đã làm: {{ $m->work_done }}</div>@endif
                        </td>
                        @if($withCost)
                            <td class="text-end">{{ $m->cost > 0 ? $vnd($m->cost) : '—' }}@if($m->finance_voucher_id)<div class="small text-success">Phiếu chi #{{ $m->finance_voucher_id }}</div>@endif</td>
                        @endif
                        <td>{{ $m->status_label }}</td>
                        <td class="pe-3">
                            @if($m->status === 'scheduled')
                                <form method="post" action="{{ route('d11.maintenances.complete', $m->id) }}" class="d-flex flex-column gap-1 mb-1">
                                    @csrf
                                    <div class="d-flex gap-1">
                                        <input class="form-control form-control-sm" type="date" name="completed_on" value="{{ now()->toDateString() }}" aria-label="Ngày hoàn thành" required>
                                        @if($m->kind !== 'repair')<input class="form-control form-control-sm" type="date" name="next_scheduled_on" aria-label="Hẹn lần kế tiếp" title="Hẹn lần kế tiếp">@endif
                                    </div>
                                    <div class="d-flex gap-1">
                                        <input class="form-control form-control-sm" name="vendor_name" value="{{ $m->vendor_name }}" maxlength="120" placeholder="Đơn vị sửa" aria-label="Đơn vị sửa">
                                        <input class="form-control form-control-sm" name="work_done" maxlength="2000" placeholder="Công việc đã làm" aria-label="Công việc đã làm">
                                        <button class="btn btn-sm btn-outline-success text-nowrap" type="submit">Hoàn thành</button>
                                    </div>
                                </form>
                                <form method="post" action="{{ route('d11.maintenances.cancel', $m->id) }}" class="d-flex gap-1">
                                    @csrf
                                    <input class="form-control form-control-sm" name="reason" maxlength="255" placeholder="Lý do hủy" aria-label="Lý do hủy" required>
                                    <button class="btn btn-sm btn-outline-danger" type="submit">Hủy</button>
                                </form>
                            @elseif($withCost && $m->status === 'completed' && ! $m->finance_voucher_id)
                                <form method="post" action="{{ route('d11.maintenances.cost', $m->id) }}" class="d-flex flex-column gap-1 d11-cost-form">
                                    @csrf
                                    <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                    <div class="d-flex gap-1">
                                        <input class="form-control form-control-sm d11-cost-input" type="number" min="1" step="1" name="cost" value="{{ $m->cost > 0 ? $m->cost : '' }}" placeholder="Chi phí (VND)" aria-label="Chi phí" required>
                                        <select class="form-select form-select-sm d11-cost-method" name="method" aria-label="Thanh toán">
                                            @foreach($costMethods as $code => $label)<option value="{{ $code }}">{{ $label }}</option>@endforeach
                                        </select>
                                    </div>
                                    <div class="d-flex gap-1">
                                        <select class="form-select form-select-sm d11-voucher-select d-none" name="finance_voucher_id" aria-label="Phiếu chi D08" disabled>
                                            <option value="">— Chọn phiếu chi D08 đã ghi sổ —</option>
                                            @foreach($linkableVouchers ?? [] as $lv)
                                                <option value="{{ $lv->id }}">#{{ $lv->id }} · {{ $lv->voucher_code }} · {{ $vnd($lv->amount) }} · {{ \Illuminate\Support\Str::limit($lv->description, 40) }}</option>
                                            @endforeach
                                        </select>
                                        <button class="btn btn-sm btn-outline-primary text-nowrap" type="submit">Ghi chi phí</button>
                                    </div>
                                </form>
                            @else
                                <span class="text-muted small">—</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

<div class="row g-3 mb-4">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Chứng từ đính kèm (hóa đơn, bảo hành)</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('d11.assets.documents.store', $asset->id) }}" enctype="multipart/form-data" class="row g-2 mb-3">
                    @csrf
                    <div class="col-md-4">
                        <select class="form-select form-select-sm" name="doc_kind" aria-label="Loại chứng từ">
                            @foreach($docKinds as $code => $label)
                                @if($code !== 'invoice' || $withCost)<option value="{{ $code }}">{{ $label }}</option>@endif
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4"><input class="form-control form-control-sm" name="title" maxlength="160" placeholder="Tiêu đề" aria-label="Tiêu đề"></div>
                    <div class="col-md-4"><input class="form-control form-control-sm" type="file" name="file" accept=".pdf,.jpg,.jpeg,.png,.webp" required aria-label="Tệp"></div>
                    <div class="col-12"><button class="btn btn-sm btn-outline-primary" type="submit">Đính kèm</button></div>
                </form>
                @if($documents->isEmpty())
                    <div class="text-center text-muted small"><strong>Chưa có dữ liệu</strong></div>
                @else
                    <ul class="list-unstyled small mb-0">
                        @foreach($documents as $doc)
                            <li><a href="{{ route('d11.assets.documents.show', [$asset->id, $doc->id]) }}">{{ $doc->title }}</a> · {{ $doc->kind_label }} · {{ $doc->uploader_name }} · {{ \App\Support\VnDate::show(substr((string) $doc->created_at, 0, 10)) }}</li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        @if($withCost)
            <div class="card h-100">
                <div class="card-header"><h2 class="h6 mb-0">Chứng từ thu chi liên kết</h2></div>
                <div class="card-body">
                    @if(! $isDisposed && ! $asset->purchase_voucher_id && $asset->cost > 0)
                        <form method="post" action="{{ route('d11.assets.purchase-payment', $asset->id) }}" class="d-flex gap-2 mb-3">
                            @csrf
                            <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                            <select class="form-select form-select-sm" name="method" aria-label="Phương thức">
                                <option value="cash">Tiền mặt</option><option value="bank">Chuyển khoản</option>
                            </select>
                            <button class="btn btn-sm btn-outline-primary text-nowrap" type="submit">Ghi phiếu chi mua {{ $vnd($asset->cost) }}</button>
                        </form>
                    @endif
                    @if($vouchers->isEmpty())
                        <div class="text-center text-muted small"><strong>Chưa có dữ liệu</strong></div>
                    @else
                        <ul class="list-unstyled small mb-0">
                            @foreach($vouchers as $v)
                                <li>Phiếu #{{ $v->id }} · {{ $v->direction === 'in' ? 'Thu' : 'Chi' }} {{ $vnd($v->amount) }} · {{ $v->description }}</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </div>
        @endif
    </div>
</div>

@if($withCost && ! $isDisposed)
<div class="card mb-4 border-danger-subtle">
    <div class="card-header"><h2 class="h6 mb-0">Thanh lý tài sản</h2></div>
    <div class="card-body">
        <form method="post" action="{{ route('d11.assets.dispose', $asset->id) }}" class="row g-2 align-items-end">
            @csrf
            <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
            <div class="col-md-2"><label class="form-label small" for="d-date">Ngày thanh lý</label><input class="form-control form-control-sm" id="d-date" type="date" name="disposed_on" value="{{ now()->toDateString() }}" required></div>
            <div class="col-md-2"><label class="form-label small" for="d-proceeds">Tiền thu (VND)</label><input class="form-control form-control-sm" id="d-proceeds" type="number" min="0" step="1" name="proceeds" value="0" required></div>
            <div class="col-md-2">
                <label class="form-label small" for="d-method">Nhận tiền</label>
                <select class="form-select form-select-sm" id="d-method" name="method"><option value="cash">Tiền mặt</option><option value="bank">Chuyển khoản</option></select>
            </div>
            <div class="col-md-4"><label class="form-label small" for="d-reason">Lý do</label><input class="form-control form-control-sm" id="d-reason" name="reason" maxlength="255" required></div>
            <div class="col-md-2"><button class="btn btn-sm btn-danger w-100" type="submit">Thanh lý</button></div>
        </form>
        <div class="small text-muted mt-2">Giá trị còn lại được tính theo khấu hao đến ngày thanh lý. Tài sản chuyển sang "Đã thanh lý", không bị xóa.</div>
    </div>
</div>
@endif

@if($withCost && $schedule !== [])
<div class="card mb-4">
    <div class="card-header"><h2 class="h6 mb-0">Lịch khấu hao theo tháng</h2></div>
    <div class="table-responsive" style="max-height: 320px">
        <table class="table table-sm mb-0">
            <thead><tr><th class="ps-3">Kỳ</th><th class="text-end">Khấu hao</th><th class="text-end">Lũy kế</th><th class="text-end pe-3">Giá trị còn lại</th></tr></thead>
            <tbody>
            @foreach($schedule as $row)
                <tr><td class="ps-3">{{ $row['period'] }}</td><td class="text-end">{{ $vnd($row['charge']) }}</td><td class="text-end">{{ $vnd($row['accumulated']) }}</td><td class="text-end pe-3">{{ $vnd($row['book_value']) }}</td></tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif

<div class="card">
    <div class="card-header"><h2 class="h6 mb-0">Lịch sử tài sản</h2></div>
    @if($history === [])
        <div class="card-body text-center text-muted py-4"><strong>Chưa có dữ liệu</strong></div>
    @else
        <ul class="list-group list-group-flush small">
            @foreach($history as $event)
                <li class="list-group-item">{{ substr($event['at'], 0, 16) }} · <strong>{{ $event['label'] }}</strong>@if($event['reason']) — {{ $event['reason'] }}@endif @if($event['actor'])<span class="text-muted">({{ $event['actor'] }})</span>@endif</li>
            @endforeach
        </ul>
    @endif
</div>

@if($withCost)
<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.d11-cost-form').forEach(function (form) {
        const methodSelect = form.querySelector('.d11-cost-method');
        const costInput = form.querySelector('.d11-cost-input');
        const voucherSelect = form.querySelector('.d11-voucher-select');
        if (!methodSelect || !costInput || !voucherSelect) return;

        const sync = () => {
            const linking = methodSelect.value === 'link_voucher';
            voucherSelect.classList.toggle('d-none', !linking);
            voucherSelect.disabled = !linking;
            voucherSelect.required = linking;
            costInput.required = !linking;
            costInput.disabled = linking;
        };

        methodSelect.addEventListener('change', sync);
        sync();
    });
});
</script>
@endif
@endsection
