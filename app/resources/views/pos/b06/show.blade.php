@extends('layouts.metis')
@section('title', 'Ca #'.$shift->id.' · '.$shop['shop_name'])
@section('topbar', 'Chi tiết ca (B06)')

@php($money = fn ($v) => $v === null ? '—' : number_format((int) $v, 0, ',', '.').' ₫')

@section('content')
<x-page-header title="{{ $shift->register_name }} · ca #{{ $shift->id }}" subtitle="{{ $shift->status === 'closed' ? 'Đã chốt, số liệu là snapshot bất biến' : 'Đang mở' }}" :back="['url' => route('b06.history'), 'label' => 'Lịch sử ca']">
    @if($shift->status === 'closed')<a class="btn btn-sm btn-outline-secondary" target="_blank" href="{{ route('b06.print', $shift->id) }}">In báo cáo</a>@endif
</x-page-header>

@if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif

<div class="row g-3">
    <div class="col-lg-7">
        <div class="card mb-3"><div class="card-body">
            <dl class="row small mb-0">
                <dt class="col-6">Người mở</dt><dd class="col-6">{{ $names['opened_by'] }} · {{ $shift->opened_at }}</dd>
                <dt class="col-6">Đang giữ két / đã bàn giao cho</dt><dd class="col-6">{{ $names['handover_to'] ?? '—' }}</dd>
                <dt class="col-6">Người chốt</dt><dd class="col-6">{{ $names['closed_by'] ?? '—' }} {{ $shift->closed_at }}</dd>
                <dt class="col-6">Tiền đầu ca</dt><dd class="col-6">{{ $money($report['opening'] ?? 0) }}</dd>
                @foreach($methods as $code => $label)
                    <dt class="col-6">Doanh thu {{ $label }}</dt><dd class="col-6">{{ $money($report['sales_by_method'][$code] ?? 0) }}</dd>
                @endforeach
                <dt class="col-6">Hoàn tiền</dt><dd class="col-6">{{ $money($report['refunds_total'] ?? 0) }}</dd>
                <dt class="col-6">Thu khác / Chi</dt><dd class="col-6">{{ $money($report['other_in'] ?? 0) }} / {{ $money($report['expense'] ?? 0) }}</dd>
                <dt class="col-6 fw-bold">Tiền mặt dự kiến</dt><dd class="col-6 fw-bold">{{ $money($report['expected'] ?? 0) }}</dd>
                <dt class="col-6">Thực đếm</dt><dd class="col-6">{{ $money($shift->counted_cash) }}</dd>
                <dt class="col-6">Chênh lệch</dt><dd class="col-6">{{ $money($shift->difference) }}@if($adjustmentTotals['approved_delta'] !== 0) · sau điều chỉnh {{ $money($adjustmentTotals['adjusted_difference']) }}@endif</dd>
                <dt class="col-6">Lý do chênh lệch</dt><dd class="col-6">{{ $shift->close_note ?? '—' }}</dd>
                <dt class="col-6">Phê duyệt</dt><dd class="col-6">{{ $shift->approved_at ? ($names['approved_by'].' · '.$shift->approved_at) : 'Chưa duyệt' }} {{ $shift->approval_note }}</dd>
            </dl>
        </div></div>

        <div class="card mb-3"><div class="card-header">Bút toán điều chỉnh</div>
            <ul class="list-group list-group-flush">
            @forelse($adjustments as $adjustment)
                <li class="list-group-item small d-flex justify-content-between align-items-center">
                    <span>{{ $money($adjustment->amount_delta) }} · {{ $adjustment->reason }} · {{ $adjustment->requested_by_name }} · {{ $adjustment->status }}</span>
                    @if($canApprove && $adjustment->status === 'pending')
                        <span class="d-flex gap-1">
                            <form method="post" action="{{ route('b06.adjustments.decide', $adjustment->id) }}">@csrf<input type="hidden" name="decision" value="approve"><button class="btn btn-sm btn-outline-success">Duyệt</button></form>
                            <form method="post" action="{{ route('b06.adjustments.decide', $adjustment->id) }}">@csrf<input type="hidden" name="decision" value="reject"><button class="btn btn-sm btn-outline-danger">Từ chối</button></form>
                        </span>
                    @endif
                </li>
            @empty
                <li class="list-group-item small text-muted">Chưa có dữ liệu</li>
            @endforelse
            </ul>
        </div>

        <div class="card"><div class="card-header">Nhật ký</div>
            <ul class="list-group list-group-flush">
            @forelse($trail as $log)
                <li class="list-group-item small">{{ $log->created_at }} · {{ $log->action }} · {{ $log->user_name }} {{ $log->reason }}</li>
            @empty
                <li class="list-group-item small text-muted">Chưa có dữ liệu</li>
            @endforelse
            </ul>
        </div>
    </div>

    <div class="col-lg-5">
        @if($canApprove && $shift->status === 'closed' && ! $shift->approved_at)
        <div class="card mb-3"><div class="card-header">Phê duyệt báo cáo chốt ca</div><div class="card-body">
            <form method="post" action="{{ route('b06.review', $shift->id) }}" class="row g-2">
                @csrf
                <div class="col-12"><label class="form-label small" for="rv-note">Ghi chú</label><input class="form-control form-control-sm" id="rv-note" name="note" maxlength="200"></div>
                <div class="col-12 d-flex gap-2">
                    <button class="btn btn-sm btn-success" name="decision" value="approve">Phê duyệt</button>
                    <button class="btn btn-sm btn-outline-warning" name="decision" value="request_explanation">Yêu cầu giải trình</button>
                </div>
            </form>
        </div></div>
        @endif

        @if($canExplain)
        <div class="card mb-3"><div class="card-header">Giải trình</div><div class="card-body">
            <form method="post" action="{{ route('b06.explain', $shift->id) }}">
                @csrf
                <label class="form-label small" for="ex-text">Nội dung</label>
                <input class="form-control form-control-sm mb-2" id="ex-text" name="explanation" maxlength="255" required>
                <button class="btn btn-sm btn-outline-primary">Gửi giải trình</button>
            </form>
        </div></div>
        @endif

        @if($canRequestAdjustment && $shift->status === 'closed')
        <div class="card"><div class="card-header">Đề nghị điều chỉnh</div><div class="card-body">
            <form method="post" action="{{ route('b06.adjustments.store', $shift->id) }}" class="row g-2">
                @csrf
                <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <div class="col-12"><label class="form-label small" for="adj-amount">Số tiền điều chỉnh (âm hoặc dương, ₫)</label><input class="form-control form-control-sm" id="adj-amount" name="amount_delta" type="number" required></div>
                <div class="col-12"><label class="form-label small" for="adj-reason">Lý do</label><input class="form-control form-control-sm" id="adj-reason" name="reason" maxlength="255" required></div>
                <div class="col-12"><button class="btn btn-sm btn-outline-primary">Tạo đề nghị</button></div>
            </form>
        </div></div>
        @endif
    </div>
</div>
@endsection
