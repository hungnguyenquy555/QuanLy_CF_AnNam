@extends('layouts.metis')
@section('title', 'Ca bán & két tiền · '.$shop['shop_name'])
@section('topbar', 'Ca bán & két tiền (B06)')

@php($money = fn ($v) => number_format((int) $v, 0, ',', '.').' ₫')

@section('content')
<x-page-header title="Ca bán & két tiền" subtitle="Mở ca, thu chi trong ca, bàn giao và chốt ca">
    <a class="btn btn-sm btn-outline-secondary" href="{{ route('b06.history') }}">Lịch sử ca</a>
</x-page-header>

@if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif

@if($overdue->isNotEmpty())
<div class="alert alert-warning">
    <strong>Ca chưa đóng quá {{ $warningHours }} giờ:</strong>
    @foreach($overdue as $late)
        <a href="{{ route('b06.show', $late->id) }}">{{ $late->register_name }} ({{ $late->opened_by_name }}, {{ $late->open_hours }} giờ)</a>@if(! $loop->last), @endif
    @endforeach
</div>
@endif

@if(! $shift)
    <div class="card"><div class="card-body">
        <p class="text-muted">Chưa có ca đang mở.</p>
        @if($canOperate)
        <form method="post" action="{{ route('b06.open') }}" class="row g-2">
            @csrf
            <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::uuid() }}">
            <div class="col-md-4">
                <label class="form-label small" for="b06-register">Két</label>
                <input class="form-control form-control-sm" id="b06-register" name="register_name" list="b06-registers" maxlength="60" value="{{ $registers[0] ?? '' }}">
                <datalist id="b06-registers">@foreach($registers as $name)<option value="{{ $name }}">@endforeach</datalist>
            </div>
            <div class="col-md-4">
                <label class="form-label small" for="b06-opening">Tiền đầu ca thực đếm (₫)</label>
                <input class="form-control form-control-sm" id="b06-opening" name="opening_cash" type="number" min="0" step="1000">
            </div>
            @if($canApprove)
            <div class="col-md-4">
                <label class="form-label small" for="b06-cashier">Thu ngân chịu trách nhiệm</label>
                <select class="form-select form-select-sm" id="b06-cashier" name="cashier_id">
                    <option value="">Tôi</option>
                    @foreach($staff as $person)<option value="{{ $person->id }}">{{ $person->name }}</option>@endforeach
                </select>
            </div>
            @endif
            <div class="col-12 form-check ms-2">
                <input class="form-check-input" type="checkbox" id="b06-confirm" name="confirm_count" value="1" required>
                <label class="form-check-label small" for="b06-confirm">Tôi đã kiểm đếm và nhận bàn giao tiền đầu ca</label>
            </div>
            <div class="col-12"><button class="btn btn-primary btn-sm">Mở ca</button></div>
        </form>
        @endif
    </div></div>
@else
    <div class="row g-3">
        <div class="col-lg-7">
            <div class="card mb-3">
                <div class="card-header d-flex justify-content-between">
                    <span>{{ $shift->register_name }} · mở lúc {{ $shift->opened_at }}</span>
                    <span class="text-muted small">Đang giữ két: {{ $holderName }}</span>
                </div>
                <div class="card-body">
                    <dl class="row small mb-0">
                        <dt class="col-7">Tiền đầu ca</dt><dd class="col-5 text-end">{{ $money($summary['opening']) }}</dd>
                        @foreach($methods as $code => $label)
                            <dt class="col-7">Doanh thu {{ $label }}</dt><dd class="col-5 text-end">{{ $money($summary['sales_by_method'][$code] ?? 0) }}</dd>
                        @endforeach
                        <dt class="col-7">Hoàn tiền mặt</dt><dd class="col-5 text-end">{{ $money($summary['cash_refunds']) }}</dd>
                        <dt class="col-7">Thu khác</dt><dd class="col-5 text-end">{{ $money($summary['other_in']) }}</dd>
                        <dt class="col-7">Chi trong ca</dt><dd class="col-5 text-end">{{ $money($summary['expense']) }}</dd>
                        <dt class="col-7">Bàn giao vào / ra</dt><dd class="col-5 text-end">{{ $money($summary['handover_in']) }} / {{ $money($summary['handover_out']) }}</dd>
                        <dt class="col-7 fw-bold">Tiền mặt dự kiến trong két</dt><dd class="col-5 text-end fw-bold">{{ $money($summary['expected']) }}</dd>
                    </dl>
                </div>
            </div>

            <div class="card">
                <div class="card-header">Phiếu thu / chi trong ca</div>
                <ul class="list-group list-group-flush">
                    @forelse($movements as $movement)
                        <li class="list-group-item small">{{ $movement->created_at }} · {{ $movement->type === 'in' ? '+' : '−' }}{{ $money($movement->amount) }} · {{ $movement->reason }} · {{ $movement->user_name }}</li>
                    @empty
                        <li class="list-group-item small text-muted">Chưa có dữ liệu</li>
                    @endforelse
                </ul>
            </div>
        </div>

        @if($canOperate)
        <div class="col-lg-5">
            <div class="card mb-3"><div class="card-header">Ghi thu / chi / bàn giao tiền</div><div class="card-body">
                <form method="post" action="{{ route('b06.movement', $shift->id) }}" class="row g-2">
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                    <div class="col-6">
                        <label class="form-label small" for="b06-kind">Loại</label>
                        <select class="form-select form-select-sm" id="b06-kind" name="kind">
                            <option value="other_in">Thu khác</option>
                            <option value="expense">Chi (hạn mức thu ngân {{ $money($expenseLimit) }})</option>
                            <option value="handover_in">Bàn giao vào két</option>
                            <option value="handover_out">Bàn giao ra khỏi két</option>
                        </select>
                    </div>
                    <div class="col-6"><label class="form-label small" for="b06-amount">Số tiền (₫)</label><input class="form-control form-control-sm" id="b06-amount" name="amount" type="number" min="1" required></div>
                    <div class="col-12"><label class="form-label small" for="b06-reason">Lý do</label><input class="form-control form-control-sm" id="b06-reason" name="reason" maxlength="150" required></div>
                    <div class="col-6"><label class="form-label small" for="b06-voucher">Số chứng từ</label><input class="form-control form-control-sm" id="b06-voucher" name="voucher_ref" maxlength="40"></div>
                    <div class="col-6">
                        <label class="form-label small" for="b06-counterpart">Người giao/nhận</label>
                        <select class="form-select form-select-sm" id="b06-counterpart" name="counterpart_id">
                            <option value="">—</option>
                            @foreach($staff as $person)<option value="{{ $person->id }}">{{ $person->name }}</option>@endforeach
                        </select>
                    </div>
                    <div class="col-12"><button class="btn btn-outline-primary btn-sm">Ghi nhận</button></div>
                </form>
            </div></div>

            <div class="card"><div class="card-header">Chốt ca</div><div class="card-body">
                <form method="post" action="{{ route('b06.close', $shift->id) }}" class="row g-2">
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                    <div class="col-12"><label class="form-label small" for="b06-counted">Tiền mặt thực đếm (₫)</label><input class="form-control form-control-sm" id="b06-counted" name="counted_cash" type="number" min="0"></div>
                    <p class="small text-muted mb-0 col-12">Hoặc nhập số tờ theo mệnh giá:</p>
                    @foreach($denominations as $value)
                        <div class="col-4"><label class="form-label small" for="b06-d{{ $value }}">{{ number_format($value, 0, ',', '.') }}</label><input class="form-control form-control-sm" id="b06-d{{ $value }}" name="denominations[{{ $value }}]" type="number" min="0"></div>
                    @endforeach
                    <div class="col-12"><label class="form-label small" for="b06-note">Lý do chênh lệch (bắt buộc nếu lệch)</label><input class="form-control form-control-sm" id="b06-note" name="close_note" maxlength="255"></div>
                    <div class="col-12"><button class="btn btn-danger btn-sm">Chốt ca</button></div>
                </form>
            </div></div>
        </div>
        @endif
    </div>
@endif
@endsection
