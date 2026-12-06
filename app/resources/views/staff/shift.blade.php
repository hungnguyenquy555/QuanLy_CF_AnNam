@extends('layouts.metis')
@section('title', 'Ca & két tiền · '.$shop['shop_name'])
@section('topbar', 'Ca & két tiền')
@section('content')
@php $money = fn ($value) => number_format((int) $value, 0, ',', '.').' ₫'; @endphp
<x-page-header title="Ca bán hàng & két tiền" subtitle="Mở ca với tiền đầu ca, theo dõi tiền trong két và đếm két khi chốt ca.">
    <x-slot:meta>
        @if($shift)
            <span class="badge bg-success-subtle text-success-emphasis"><i class="bi bi-unlock me-1"></i>Mở từ {{ \Carbon\Carbon::parse($shift->opened_at)->format('H:i d/m') }}</span>
        @else
            <span class="badge bg-secondary-subtle text-secondary-emphasis"><i class="bi bi-lock me-1"></i>Chưa mở ca</span>
        @endif
    </x-slot:meta>
</x-page-header>

@if(! $shift)
<div class="row justify-content-center">
    <div class="col-md-8 col-lg-5">
        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-door-open me-2"></i>Mở ca mới</h2></div>
            <div class="card-body">
                <p class="text-muted small">Đếm tiền lẻ có sẵn trong két trước khi bán. Mọi khoản thu và hoàn tiền sẽ được tính vào ca này.</p>
                <form method="post" action="{{ route('staff.shift.open') }}">@csrf
                    <label class="form-label" for="opening_cash">Tiền đầu ca trong két</label>
                    <input class="form-control form-control-lg mb-3" type="number" id="opening_cash" name="opening_cash" min="0" value="{{ old('opening_cash', 0) }}" required>
                    <button class="btn btn-primary w-100"><i class="bi bi-unlock me-1"></i> Mở ca</button>
                </form>
            </div>
        </div>
    </div>
</div>
@else
<div class="stat-strip">
    <div class="stat"><span class="stat-label">Tiền đầu ca</span><span class="stat-value">{{ $money($summary['opening']) }}</span></div>
    <div class="stat"><span class="stat-label">Thu tiền mặt</span><span class="stat-value">{{ $money($summary['cash_sales']) }}</span></div>
    <div class="stat"><span class="stat-label">Thu chuyển khoản</span><span class="stat-value">{{ $money($summary['transfer_sales']) }}</span></div>
    <div class="stat is-alert"><span class="stat-label">Tiền mặt dự kiến trong két</span><span class="stat-value">{{ $money($summary['expected']) }}</span></div>
</div>

<div class="row g-4">
    <div class="col-lg-7">
        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-list-check me-2"></i>Tóm tắt ca</h2></div>
            <ul class="list-group list-group-flush">
                <li class="list-group-item d-flex justify-content-between"><span>Người mở ca</span><span>{{ $openedBy }}</span></li>
                <li class="list-group-item d-flex justify-content-between"><span>Số lần thu tiền</span><span>{{ $summary['payments_count'] }}</span></li>
                <li class="list-group-item d-flex justify-content-between"><span>Tiền đầu ca</span><span>{{ $money($summary['opening']) }}</span></li>
                <li class="list-group-item d-flex justify-content-between"><span>+ Thu tiền mặt</span><span>{{ $money($summary['cash_sales']) }}</span></li>
                <li class="list-group-item d-flex justify-content-between"><span>+ Nộp thêm vào két</span><span>{{ $money($summary['cash_in']) }}</span></li>
                <li class="list-group-item d-flex justify-content-between"><span>− Chi từ két</span><span>{{ $money($summary['cash_out']) }}</span></li>
                <li class="list-group-item d-flex justify-content-between"><span>− Hoàn tiền mặt</span><span>{{ $money($summary['cash_refunds']) }}</span></li>
                <li class="list-group-item d-flex justify-content-between fw-bold"><span>= Tiền mặt dự kiến</span><span>{{ $money($summary['expected']) }}</span></li>
                <li class="list-group-item d-flex justify-content-between text-muted"><span>Chuyển khoản (không nằm trong két)</span><span>{{ $money($summary['transfer_sales'] - $summary['transfer_refunds']) }}</span></li>
            </ul>
        </div>

        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-arrow-left-right me-2"></i>Thu / chi khác trong ca</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('staff.shift.movement') }}" class="row g-2">@csrf
                    <div class="col-sm-4">
                        <select class="form-select" name="type" aria-label="Loại">
                            <option value="out">Chi từ két</option>
                            <option value="in">Nộp thêm vào két</option>
                        </select>
                    </div>
                    <div class="col-sm-3"><input class="form-control" type="number" name="amount" min="1" placeholder="Số tiền" aria-label="Số tiền" required></div>
                    <div class="col-sm-5"><input class="form-control" name="reason" maxlength="200" placeholder="Lý do (mua đá, đổi tiền lẻ...)" aria-label="Lý do" required></div>
                    <div class="col-12"><button class="btn btn-outline-primary">Ghi khoản</button></div>
                </form>
            </div>
            @if($movements->isNotEmpty())
            <ul class="list-group list-group-flush">
                @foreach($movements as $movement)
                <li class="list-group-item d-flex justify-content-between gap-2">
                    <span>{{ $movement->reason }} <small class="text-muted">· {{ \Carbon\Carbon::parse($movement->created_at)->format('H:i') }} · {{ $movement->user_name }}</small></span>
                    <strong class="{{ $movement->type === 'in' ? 'text-success' : 'text-danger' }}">{{ $movement->type === 'in' ? '+' : '−' }}{{ $money($movement->amount) }}</strong>
                </li>
                @endforeach
            </ul>
            @endif
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card border-warning-subtle">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-lock me-2"></i>Chốt ca</h2></div>
            <div class="card-body">
                <p class="text-muted small">Đếm toàn bộ tiền mặt trong két rồi nhập số thực đếm. Hệ thống tính chênh lệch so với {{ $money($summary['expected']) }} dự kiến.</p>
                <form method="post" action="{{ route('staff.shift.close') }}" onsubmit="return confirm('Chốt ca? Sau khi chốt không sửa được số liệu ca này.')">@csrf
                    <div class="mb-3">
                        <label class="form-label" for="counted_cash">Tiền mặt thực đếm</label>
                        <input class="form-control form-control-lg" type="number" id="counted_cash" name="counted_cash" min="0" value="{{ old('counted_cash') }}" required data-expected="{{ $summary['expected'] }}">
                        <div class="mt-2 fw-semibold" id="close-difference"></div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="close_note">Ghi chú / lý do chênh lệch</label>
                        <input class="form-control" id="close_note" name="close_note" maxlength="255" value="{{ old('close_note') }}">
                    </div>
                    <button class="btn btn-warning w-100"><i class="bi bi-lock me-1"></i> Chốt ca</button>
                </form>
            </div>
        </div>
    </div>
</div>
<script>
(() => {
    const input = document.getElementById('counted_cash');
    const output = document.getElementById('close-difference');
    const format = (value) => new Intl.NumberFormat('vi-VN').format(value) + ' ₫';
    const update = () => {
        if (input.value === '') { output.textContent = ''; return; }
        const diff = Number(input.value) - Number(input.dataset.expected);
        output.textContent = diff === 0 ? 'Khớp với tiền dự kiến' : (diff > 0 ? 'Thừa ' : 'Thiếu ') + format(Math.abs(diff));
        output.className = 'mt-2 fw-semibold ' + (diff === 0 ? 'text-success' : 'text-danger');
    };
    input.addEventListener('input', update);
    update();
})();
</script>
@endif

<div class="card mt-4">
    <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-clock-history me-2"></i>Các ca đã chốt</h2></div>
    @if($history->isEmpty())
        <div class="card-body text-muted small">Chưa có ca nào được chốt.</div>
    @else
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead><tr><th class="ps-3">Ca</th><th>Mở</th><th>Chốt</th><th class="text-end">Dự kiến</th><th class="text-end">Thực đếm</th><th class="text-end pe-3">Chênh lệch</th></tr></thead>
            <tbody>
            @foreach($history as $closed)
                <tr>
                    <td class="ps-3"><a href="{{ route('staff.shift.print', $closed->id) }}" target="_blank">#{{ $closed->id }} · In báo cáo</a></td>
                    <td>{{ \Carbon\Carbon::parse($closed->opened_at)->format('d/m H:i') }} <small class="text-muted">{{ $closed->opened_by_name }}</small></td>
                    <td>{{ \Carbon\Carbon::parse($closed->closed_at)->format('d/m H:i') }} <small class="text-muted">{{ $closed->closed_by_name }}</small></td>
                    <td class="text-end">{{ $money($closed->expected_cash) }}</td>
                    <td class="text-end">{{ $money($closed->counted_cash) }}</td>
                    <td class="text-end pe-3 {{ $closed->difference == 0 ? 'text-success' : 'text-danger' }}" @if($closed->close_note) title="{{ $closed->close_note }}" @endif>{{ $closed->difference > 0 ? '+' : '' }}{{ $money($closed->difference) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    @endif
</div>
@endsection
