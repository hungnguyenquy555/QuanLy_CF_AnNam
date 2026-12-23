@extends('layouts.metis')
@section('title', 'Đối soát chuyển khoản · '.$shop['shop_name'])
@section('topbar', 'Đối soát chuyển khoản')

@section('content')
<x-page-header title="Đối soát chuyển khoản" subtitle="Chuyển khoản, ví và thẻ: chờ xác minh, lệch tiền, đã khớp">
</x-page-header>

<form method="get" class="row g-2 mb-3">
    <div class="col-md-3">
        <label class="form-label small" for="rc-state">Tình trạng</label>
        <select class="form-select form-select-sm" id="rc-state" name="state">
            <option value="">Tất cả</option>
            @foreach(['pending' => 'Chờ xác minh', 'mismatch' => 'Lệch tiền', 'matched' => 'Đã khớp'] as $code => $label)
                <option value="{{ $code }}" @selected(($filters['state'] ?? '') === $code)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-md-3"><label class="form-label small" for="rc-from">Từ ngày</label><input class="form-control form-control-sm" id="rc-from" type="date" name="from" value="{{ $filters['from'] ?? '' }}"></div>
    <div class="col-md-3"><label class="form-label small" for="rc-to">Đến ngày</label><input class="form-control form-control-sm" id="rc-to" type="date" name="to" value="{{ $filters['to'] ?? '' }}"></div>
    <div class="col-md-3 d-flex align-items-end"><button class="btn btn-sm btn-primary">Lọc</button></div>
</form>

<div class="table-responsive">
<table class="table table-sm align-middle">
    <thead><tr><th>#</th><th>Đơn</th><th>Phương thức</th><th class="text-end">Số tiền</th><th>Trạng thái</th><th>Mã giao dịch</th><th>Đối soát</th><th>Ghi chú</th></tr></thead>
    <tbody>
    @forelse($rows as $row)
        <tr>
            <td>{{ $row->id }}</td>
            <td><a href="{{ route('b04.show', $row->order_id) }}">{{ $row->order_code ?: '#'.$row->order_id }}</a></td>
            <td>{{ $methodLabels[$row->method] ?? $row->method }}</td>
            <td class="text-end">{{ number_format((int) $row->amount, 0, ',', '.') }} ₫</td>
            <td>{{ $statusLabels[$row->status] ?? $row->status }}</td>
            <td>{{ $row->bank_transaction_id ?? '—' }}</td>
            <td>{{ ['matched' => 'Đã khớp', 'mismatch' => 'Lệch tiền'][$row->reconcile_status] ?? 'Chưa đối soát' }}</td>
            <td class="small">{{ $row->failure_reason }}</td>
        </tr>
    @empty
        <tr><td colspan="8" class="text-muted">Chưa có dữ liệu</td></tr>
    @endforelse
    </tbody>
</table>
</div>
@endsection
