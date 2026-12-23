@extends('layouts.metis')
@section('title', 'Quản lý công nợ · '.$shop['shop_name'])
@section('topbar', 'Quản lý công nợ')

@section('content')
<x-page-header
    title="Quản lý công nợ"
    subtitle="Khoản phải thu, phải trả, cảnh báo đến hạn / quá hạn và tuổi nợ. Công nợ chỉ hình thành khi được duyệt, không thanh toán vượt dư nợ, không xóa khoản đã phát sinh."
/>

@include('admin.d10._nav')

<div class="row g-3 mb-4">
    <div class="col-md-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Tổng phải thu</div>
        <div class="h5 mb-0">{{ \App\Domains\Shared\MoneyService::formatVnd($aging['receivable_total']) }}</div>
    </div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Tổng phải trả (gồm NCC)</div>
        <div class="h5 mb-0">{{ \App\Domains\Shared\MoneyService::formatVnd($aging['payable_total']) }}</div>
    </div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Sắp đến hạn ({{ $alerts['warning_days'] }} ngày)</div>
        <div class="h5 mb-0 text-warning">{{ \App\Domains\Shared\MoneyService::formatVnd($alerts['due_soon_total']) }}</div>
        <div class="small text-muted">{{ count($alerts['due_soon']) }} khoản</div>
    </div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Quá hạn</div>
        <div class="h5 mb-0 text-danger">{{ \App\Domains\Shared\MoneyService::formatVnd($alerts['overdue_total']) }}</div>
        <div class="small text-muted">{{ count($alerts['overdue']) }} khoản</div>
    </div></div></div>
</div>

<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <h2 class="h6 mb-0">Cảnh báo công nợ đến hạn &amp; quá hạn</h2>
        <form method="get" action="{{ route('d10.index') }}" class="d-flex gap-2 align-items-center">
            <label class="small text-muted" for="warning-days">Báo trước</label>
            <input class="form-control form-control-sm" style="width: 5rem" id="warning-days" type="number" min="1" max="90" name="warning_days" value="{{ $alerts['warning_days'] }}">
            <span class="small text-muted">ngày</span>
            <button class="btn btn-sm btn-outline-primary" type="submit">Áp dụng</button>
        </form>
    </div>
    @if(empty($alerts['due_soon']) && empty($alerts['overdue']))
        <div class="card-body text-center text-muted py-4"><strong>Chưa có dữ liệu</strong><div class="small">Không có khoản nào sắp đến hạn hoặc quá hạn.</div></div>
    @else
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th class="ps-3">Tình trạng</th><th>Đối tác</th><th>Loại</th><th>Chứng từ</th><th>Hạn trả</th><th class="text-end">Dư nợ</th><th class="pe-3">Tuổi nợ</th></tr></thead>
                <tbody>
                @foreach(array_merge($alerts['overdue'], $alerts['due_soon']) as $item)
                    <tr>
                        <td class="ps-3">
                            @if($item['days_to_due'] < 0)
                                <span class="badge bg-danger-subtle text-danger-emphasis">Quá hạn {{ $item['overdue_days'] }} ngày</span>
                            @else
                                <span class="badge bg-warning-subtle text-warning-emphasis">Còn {{ $item['days_to_due'] }} ngày</span>
                            @endif
                        </td>
                        <td>
                            @if($item['source'] === 'debt')
                                <a href="{{ route('d10.debts.show', $item['debt_id']) }}">{{ $item['party'] }}</a>
                            @else
                                <a href="{{ route('d10.suppliers.show', $item['supplier_id']) }}">{{ $item['party'] }}</a>
                            @endif
                        </td>
                        <td>{{ $item['kind_label'] }}</td>
                        <td class="small">{{ $item['document'] }}</td>
                        <td>{{ \App\Support\VnDate::show($item['due_on']) }}</td>
                        <td class="text-end fw-semibold">{{ \App\Domains\Shared\MoneyService::formatVnd($item['remaining']) }}</td>
                        <td class="pe-3 small">{{ $buckets[$item['bucket']] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

<div class="card mb-4">
    <div class="card-header"><h2 class="h6 mb-0">Tuổi nợ</h2></div>
    <div class="table-responsive">
        <table class="table table-sm mb-0">
            <thead><tr><th class="ps-3">Nhóm</th>@foreach($buckets as $label)<th class="text-end">{{ $label }}</th>@endforeach</tr></thead>
            <tbody>
                <tr><td class="ps-3">Phải thu</td>@foreach($buckets as $key => $label)<td class="text-end">{{ \App\Domains\Shared\MoneyService::formatVnd($aging['receivable'][$key]) }}</td>@endforeach</tr>
                <tr><td class="ps-3">Phải trả</td>@foreach($buckets as $key => $label)<td class="text-end">{{ \App\Domains\Shared\MoneyService::formatVnd($aging['payable'][$key]) }}</td>@endforeach</tr>
            </tbody>
        </table>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><h2 class="h6 mb-0">Ghi nhận công nợ mới (khách mua chịu / đối tác)</h2></div>
    <div class="card-body">
        @unless($canApprove)
            <div class="alert alert-info py-2 small">Khoản do Kế toán ghi nhận sẽ ở trạng thái <strong>Chờ chủ duyệt</strong> và chỉ được thanh toán sau khi Chủ quán duyệt.</div>
        @endunless
        <form method="post" action="{{ route('d10.debts.store') }}" class="row g-3">
            @csrf
            <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
            <div class="col-md-2">
                <label class="form-label" for="debt-kind">Loại</label>
                <select class="form-select" id="debt-kind" name="kind">
                    @foreach($kinds as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="debt-party">Khách hàng / đối tác <span class="text-danger">*</span></label>
                <input class="form-control" id="debt-party" name="party_name" maxlength="120" required>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="debt-amount">Số tiền (VND) <span class="text-danger">*</span></label>
                <input class="form-control" id="debt-amount" type="number" name="amount" min="1" step="1" required>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="debt-due">Hạn thanh toán</label>
                <input class="form-control" id="debt-due" type="date" name="due_on">
            </div>
            <div class="col-md-1">
                <label class="form-label" for="debt-term">Số ngày</label>
                <input class="form-control" id="debt-term" type="number" name="term_days" min="0" max="365" placeholder="30">
            </div>
            <div class="col-md-2">
                <label class="form-label" for="debt-note">Số chứng từ / căn cứ <span class="text-danger">*</span></label>
                <input class="form-control" id="debt-note" name="note" maxlength="255" required placeholder="VD: HĐ 0012, đơn #123">
            </div>
            <div class="col-12"><button class="btn btn-primary" type="submit">Ghi nhận công nợ</button></div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <form method="get" action="{{ route('d10.index') }}" class="row g-2 align-items-end">
            <div class="col-md-3"><input class="form-control form-control-sm" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Tìm đối tác, chứng từ"></div>
            <div class="col-md-2">
                <select class="form-select form-select-sm" name="kind">
                    <option value="">Tất cả loại</option>
                    @foreach($kinds as $key => $label)<option value="{{ $key }}" @selected(($filters['kind'] ?? '') === $key)>{{ $label }}</option>@endforeach
                </select>
            </div>
            <div class="col-md-2">
                <select class="form-select form-select-sm" name="status">
                    <option value="">Tất cả trạng thái</option>
                    @foreach($statuses as $key => $label)<option value="{{ $key }}" @selected(($filters['status'] ?? '') === $key)>{{ $label }}</option>@endforeach
                </select>
            </div>
            <div class="col-md-2"><button class="btn btn-sm btn-outline-secondary" type="submit">Lọc</button></div>
        </form>
    </div>
    @if($debts->isEmpty())
        <div class="card-body text-center text-muted py-5"><strong>Chưa có dữ liệu</strong><div class="small mt-1">Chưa có khoản phải thu / phải trả nào.</div></div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead><tr><th class="ps-3">#</th><th>Đối tác</th><th>Loại</th><th>Chứng từ</th><th class="text-end">Số tiền</th><th class="text-end">Đã trả</th><th class="text-end">Dư nợ</th><th>Hạn trả</th><th class="pe-3">Trạng thái</th></tr></thead>
                <tbody>
                @foreach($debts as $debt)
                    <tr>
                        <td class="ps-3"><a href="{{ route('d10.debts.show', $debt->id) }}">#{{ $debt->id }}</a></td>
                        <td>{{ $debt->party_name }}</td>
                        <td>{{ $debt->kind_label }}</td>
                        <td class="small">{{ $debt->note }}</td>
                        <td class="text-end">{{ $debt->amount_formatted }}</td>
                        <td class="text-end">{{ $debt->paid_formatted }}</td>
                        <td class="text-end fw-semibold">{{ $debt->remaining_formatted }}</td>
                        <td>
                            {{ \App\Support\VnDate::show($debt->due_on ?? null) }}
                            @if($debt->overdue_days > 0)<span class="badge bg-danger-subtle text-danger-emphasis">Quá {{ $debt->overdue_days }} ngày</span>@endif
                        </td>
                        <td class="pe-3"><span class="badge bg-secondary-subtle text-secondary-emphasis">{{ $debt->status_label }}</span></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
