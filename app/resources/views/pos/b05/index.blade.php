@extends('layouts.metis')
@section('title', 'Hóa đơn & phiếu in · '.$shop['shop_name'])
@section('topbar', 'Quản lý hóa đơn & phiếu in')

@section('content')
<x-page-header title="Hóa đơn & phiếu in" subtitle="Phiếu tính tiền của quán khác hóa đơn điện tử pháp lý. In lại không tạo đơn hay doanh thu mới.">
</x-page-header>

@if(session('status'))<div class="alert alert-success">{{ session('status') }}</div>@endif

<div class="card mb-3">
    <div class="card-body">
        <form method="get" action="{{ route('b05.index') }}" class="row g-2 align-items-end">
            <div class="col-md-3"><label class="form-label small" for="b05-q">Mã phiếu / mã đơn</label>
                <input class="form-control form-control-sm" id="b05-q" name="q" value="{{ $filters['q'] ?? '' }}" maxlength="60"></div>
            <div class="col-md-2"><label class="form-label small" for="b05-status">Trạng thái</label>
                <select class="form-select form-select-sm" id="b05-status" name="status">
                    <option value="">Tất cả</option>
                    <option value="issued" @selected(($filters['status'] ?? '') === 'issued')>Đang hiệu lực</option>
                    <option value="replaced" @selected(($filters['status'] ?? '') === 'replaced')>Đã thay thế</option>
                </select></div>
            <div class="col-md-2"><label class="form-label small" for="b05-from">Từ ngày</label>
                <input type="date" class="form-control form-control-sm" id="b05-from" name="from" value="{{ $filters['from'] ?? '' }}"></div>
            <div class="col-md-2"><label class="form-label small" for="b05-to">Đến ngày</label>
                <input type="date" class="form-control form-control-sm" id="b05-to" name="to" value="{{ $filters['to'] ?? '' }}"></div>
            <div class="col-md-3 d-flex gap-2">
                <button class="btn btn-sm btn-primary" type="submit">Tra cứu</button>
                @if($canExport)<a class="btn btn-sm btn-outline-secondary" href="{{ route('b05.export', $filters) }}">Xuất CSV</a>@endif
                @if($canEditTemplate)<a class="btn btn-sm btn-outline-secondary" href="{{ route('b05.template') }}">Mẫu phiếu</a>@endif
            </div>
        </form>
    </div>
</div>

@if($canIssue)
<div class="card mb-3">
    <div class="card-body">
        <form method="post" id="b05-issue-form" class="row g-2 align-items-end" onsubmit="this.action='{{ url('pos/b05/orders') }}/'+encodeURIComponent(this.order_id.value)+'/issue'">
            @csrf
            <div class="col-md-3"><label class="form-label small" for="b05-order">Phát hành phiếu cho đơn số</label>
                <input class="form-control form-control-sm" id="b05-order" name="order_id" type="number" min="1" required></div>
            <div class="col-md-2"><button class="btn btn-sm btn-primary" type="submit">Phát hành phiếu</button></div>
        </form>
    </div>
</div>
@endif

<div class="card">
    <div class="table-responsive">
        <table class="table table-sm mb-0">
            <thead><tr><th>Mã phiếu</th><th>Đơn</th><th>Phát hành</th><th>Trạng thái</th><th>HĐĐT</th><th></th></tr></thead>
            <tbody>
            @forelse($invoices as $invoice)
                <tr>
                    <td>{{ $invoice->invoice_code }}</td>
                    <td>{{ $invoice->order_code ?: '#'.$invoice->order_id }}</td>
                    <td>{{ \App\Support\VnDate::show($invoice->issued_at) }}</td>
                    <td>{{ $invoice->status === 'issued' ? 'Đang hiệu lực' : 'Đã thay thế' }}</td>
                    <td>{{ $invoice->einvoice_status ?: '—' }}</td>
                    <td><a href="{{ route('b05.show', $invoice->id) }}">Chi tiết</a></td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-center text-muted">Chưa có dữ liệu</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="card-footer">{{ $invoices->links() }}</div>
</div>
@endsection