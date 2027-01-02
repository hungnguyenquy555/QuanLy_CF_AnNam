@extends('layouts.metis')
@section('title', 'Chuyển quỹ · '.$shop['shop_name'])
@section('topbar', 'Sổ quỹ & dòng tiền')

@section('content')
@php
    $vnd = fn (int $amount): string => \App\Domains\Shared\MoneyService::formatVnd($amount);
@endphp

<x-page-header title="Chuyển tiền giữa các quỹ" subtitle="Mỗi lệnh tạo hai vế cân bằng, không tính vào thu/chi toàn quán. Phí chuyển ghi riêng thành khoản chi." />

@include('admin.d09._nav')

<div class="card mb-4">
    <div class="card-header fw-semibold">Lệnh chuyển mới</div>
    <div class="card-body">
        @if($accounts->count() < 2)
            <div class="text-muted">Cần ít nhất hai quỹ đang dùng để chuyển tiền.</div>
        @else
            <form class="row g-2" method="post" action="{{ route('d09.transfers.store') }}">@csrf
                <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <div class="col-md-3"><label class="form-label small">Từ quỹ</label><select class="form-select form-select-sm" name="from_account_id">@foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->name }} ({{ $vnd((int) $a->balance) }})</option>@endforeach</select></div>
                <div class="col-md-3"><label class="form-label small">Đến quỹ</label><select class="form-select form-select-sm" name="to_account_id">@foreach($accounts as $a)<option value="{{ $a->id }}" @selected($loop->index === 1)>{{ $a->name }}</option>@endforeach</select></div>
                <div class="col-md-2"><label class="form-label small">Số tiền (₫)</label><input class="form-control form-control-sm" type="number" min="1" step="1" name="amount" required></div>
                <div class="col-md-2"><label class="form-label small">Phí chuyển (₫)</label><input class="form-control form-control-sm" type="number" min="0" step="1" name="fee" value="0"></div>
                <div class="col-md-2"><label class="form-label small">Phí trừ vào</label><select class="form-select form-select-sm" name="fee_side"><option value="from">Quỹ nguồn</option><option value="to">Quỹ đích</option></select></div>
                <div class="col-md-3"><label class="form-label small">Thời điểm</label><input class="form-control form-control-sm" type="datetime-local" name="occurred_at"></div>
                <div class="col-md-7"><label class="form-label small">Ghi chú</label><input class="form-control form-control-sm" name="note" maxlength="255"></div>
                <div class="col-md-2 d-flex align-items-end"><button class="btn btn-sm btn-primary w-100" type="submit">Ghi lệnh chuyển</button></div>
                <div class="col-12 small text-muted">Chuyển từ hoặc đến quỹ tiền mặt thì két của ca đang mở tự đổi theo, không cần ghi thêm ở trang Ca & két tiền.</div>
            </form>
        @endif
    </div>
</div>

<div class="card">
    <div class="card-header fw-semibold">Lịch sử chuyển quỹ</div>
    <div class="card-body p-0">
        @if($rows->isEmpty())
            <div class="text-center text-muted py-5"><i class="bi bi-arrow-left-right fs-2 d-block mb-2"></i><strong>Chưa có dữ liệu</strong></div>
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>#</th><th>Thời điểm</th><th>Loại</th><th>Từ → Đến</th><th class="text-end">Số tiền</th><th class="text-end">Phí</th><th>Ghi chú</th><th>Người ghi</th><th></th></tr></thead>
                    <tbody>
                    @foreach($rows as $row)
                        <tr>
                            <td>{{ $row->id }}</td>
                            <td class="small">{{ \App\Support\VnDate::show($row->occurred_at) }}</td>
                            <td>{!! $row->kind === 'reversal' ? '<span class="badge text-bg-secondary">Đảo</span>' : '<span class="badge text-bg-primary">Chuyển</span>' !!} @if($row->reversed)<span class="badge text-bg-warning">Đã đảo</span>@endif</td>
                            <td>{{ $accountNames[$row->from_account] ?? $row->from_account }} → {{ $accountNames[$row->to_account] ?? $row->to_account }}</td>
                            <td class="text-end">{{ $vnd((int) $row->amount) }}</td>
                            <td class="text-end">{{ $row->fee > 0 ? $vnd($row->fee) : '—' }}</td>
                            <td class="small">{{ $row->note }}</td>
                            <td class="small">{{ $row->created_by_name }}</td>
                            <td>
                                @if($row->kind === 'internal' && ! $row->reversed)
                                    <form class="d-flex gap-1" method="post" action="{{ route('d09.transfers.reverse', $row->id) }}">@csrf
                                        <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                                        <input class="form-control form-control-sm" name="reason" placeholder="Lý do đảo" required minlength="3">
                                        <button class="btn btn-sm btn-outline-danger" type="submit">Đảo</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
@endsection
