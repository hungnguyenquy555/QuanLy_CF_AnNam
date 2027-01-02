@extends('layouts.metis')
@section('title', 'Bảng lương kỳ '.$run->period.' · '.$shop['shop_name'])
@section('topbar', 'Chi tiết bảng lương kỳ '.$run->period.'')
@section('content')
@php
    $statusBadges = [
        'draft' => 'bg-secondary-subtle text-secondary-emphasis',
        'approved' => 'bg-info-subtle text-info-emphasis',
        'locked' => 'bg-success-subtle text-success-emphasis',
    ];
    $monthLabel = \App\Domains\Management\Services\D07_Payroll\PayrollRuleService::monthLabel($run->base_period);
@endphp

<x-page-header
    title="Bảng lương kỳ {{ $run->period }}"
    subtitle="Cơ sở: {{ $run->branch_name ?? 'Cơ sở chính' }} · Trạng thái: {{ $statuses[$run->status] ?? $run->status }}"
    :back="['url' => route('d07.index'), 'label' => 'Về danh sách bảng lương']"
>
    <a class="btn btn-outline-secondary" href="{{ route('d07.runs.export', $run->id) }}">
        <i class="bi bi-download me-1"></i>Xuất CSV
    </a>
    @if($run->status === 'draft')
        @unless($isAuto)
            <form method="post" action="{{ route('d07.runs.recalculate', $run->id) }}" class="d-inline">
                @csrf
                <button class="btn btn-outline-primary" type="submit"><i class="bi bi-arrow-clockwise me-1"></i>Tính lại nháp</button>
            </form>
        @endunless
        <form method="post" action="{{ route('d07.runs.approve', $run->id) }}" class="d-inline"
            @unless($monthIsOver || $run->is_supplement) onsubmit="return confirm('{{ ucfirst($monthLabel) }} chưa hết. Duyệt bây giờ thì giờ công từ nay đến cuối tháng không vào bảng này. Vẫn duyệt?')" @endunless>
            @csrf
            <input type="hidden" name="seen_total_net" value="{{ $run->total_net }}">
            <button class="btn btn-info text-white" type="submit"><i class="bi bi-check2-circle me-1"></i>Phê duyệt</button>
        </form>
    @elseif($run->status === 'approved')
        <form method="post" action="{{ route('d07.runs.lock', $run->id) }}" class="d-inline">
            @csrf
            <button class="btn btn-success" type="submit"><i class="bi bi-lock me-1"></i>Chốt cứng bảng lương</button>
        </form>
    @elseif($run->status === 'locked')
        <form method="post" action="{{ route('d07.runs.store') }}" class="d-inline">
            @csrf
            <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
            <input type="hidden" name="period" value="{{ $run->base_period }}">
            <input type="hidden" name="branch_id" value="{{ $run->branch_id }}">
            <input type="hidden" name="is_supplement" value="1">
            <button class="btn btn-outline-primary" type="submit"><i class="bi bi-plus-circle me-1"></i>Tạo kỳ bổ sung</button>
        </form>
    @endif
</x-page-header>

@foreach($autoProblems as $problem)
    <div class="alert alert-warning mb-3" role="alert"><i class="bi bi-exclamation-triangle me-1"></i>Bảng lương chưa tính lại được. {{ $problem }}</div>
@endforeach
@if($isAuto)
    <div class="alert alert-info mb-4" role="alert">
        <i class="bi bi-arrow-repeat me-1"></i>
        @if($monthIsOver)
            {{ ucfirst($monthLabel) }} đã hết. Xem lại giờ công và số tiền của từng người rồi bấm Phê duyệt.
        @else
            Máy tự tính bảng này theo giờ chấm công đến hết {{ $monthLabel }}. Đợi hết tháng rồi hãy duyệt.
        @endif
    </div>
@endif
@if($rateChanges !== [])
    <div class="alert alert-warning mb-4" role="alert">
        <strong><i class="bi bi-exclamation-triangle me-1"></i>Mức lương đã đổi sau khi hết {{ $monthLabel }}. Bảng này vẫn tính theo mức cũ:</strong>
        <ul class="mb-3 mt-1 ps-3">
            @foreach($rateChanges as $change)
                <li>{{ $change['name'] }}: {{ $change['kept'] }}, nay là {{ $change['now'] }}</li>
            @endforeach
        </ul>
        <form method="post" action="{{ route('d07.runs.recalculate', $run->id) }}">
            @csrf
            <button class="btn btn-sm btn-outline-dark" type="submit">Tính {{ $monthLabel }} theo mức mới</button>
        </form>
    </div>
@endif
@if(! empty($run->warnings))
    <div class="alert alert-warning mb-4" role="alert">
        <strong><i class="bi bi-exclamation-triangle me-1"></i>Cảnh báo dữ liệu chấm công khi lập bảng:</strong>
        <ul class="mb-0 mt-1 ps-3">
            @foreach($run->warnings as $warn)
                <li>{{ $warn['message'] }}</li>
            @endforeach
        </ul>
    </div>
@endif

<div class="stat-strip mb-4">
    <div class="stat">
        <span class="stat-label">Trạng thái</span>
        <span class="stat-value">
            <span class="badge {{ $statusBadges[$run->status] ?? '' }}">{{ $statuses[$run->status] ?? $run->status }}</span>
        </span>
        <span class="stat-note">@if($run->locked_at)Chốt lúc {{ \App\Support\VnDate::show($run->locked_at) }}@elseif($run->approved_at)Duyệt lúc {{ \App\Support\VnDate::show($run->approved_at) }}@else Đang mở bản nháp @endif</span>
    </div>
    <div class="stat">
        <span class="stat-label">Tổng thu nhập gộp</span>
        <span class="stat-value">{{ \App\Domains\Shared\MoneyService::formatVnd($run->total_gross) }}</span>
        @if($run->comparison)
            <span class="stat-note">Chênh lệch kỳ {{ $run->comparison['previous_period'] }}: {{ \App\Domains\Shared\MoneyService::formatVnd($run->comparison['delta_total_gross']) }}</span>
        @endif
    </div>
    <div class="stat">
        <span class="stat-label">Tổng thực lĩnh</span>
        <span class="stat-value">{{ \App\Domains\Shared\MoneyService::formatVnd($run->total_net) }}</span>
        @if($run->comparison)
            <span class="stat-note">Chênh lệch thực lĩnh: {{ \App\Domains\Shared\MoneyService::formatVnd($run->comparison['delta_total_net']) }}</span>
        @endif
    </div>
    <div class="stat">
        <span class="stat-label">Đã trả / Còn phải trả</span>
        <span class="stat-value text-success">{{ \App\Domains\Shared\MoneyService::formatVnd($run->total_paid) }}</span>
        <span class="stat-note text-danger">Còn nợ: {{ \App\Domains\Shared\MoneyService::formatVnd($run->remaining_amount) }}</span>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Chi tiết lương nhân viên</h2>
        <span class="badge text-bg-light border">{{ $run->items->count() }} nhân sự</span>
    </div>
    @if($run->items->isEmpty())
        <div class="card-body text-center text-muted py-5">Chưa có dữ liệu dòng lương.</div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Nhân viên</th>
                        <th class="text-end">Giờ công</th>
                        <th class="text-end">Lương cơ bản</th>
                        <th class="text-end">Tăng ca</th>
                        <th class="text-end">Cộng thêm</th>
                        <th class="text-end">Trừ</th>
                        <th class="text-end">Thực lĩnh</th>
                        <th class="text-end">Đã trả / Nợ</th>
                        <th class="text-end pe-3">Phiếu lương</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($run->items as $it)
                        <tr>
                            <td class="ps-3">
                                <div class="fw-semibold">{{ $it->display_name }}</div>
                                <small class="text-muted font-monospace">{{ $it->employee_code ?? 'U-'.$it->user_id }} · {{ $payBases[$it->meta['pay_basis'] ?? 'hourly'] ?? '' }}</small>
                            </td>
                            <td class="text-end text-nowrap">
                                <div>{{ \App\Domains\Management\Services\D07_Payroll\PayrollService::hours($it->worked_minutes) }}</div>
                                @if($it->overtime_minutes > 0)
                                    <small class="text-muted">Tăng ca: {{ \App\Domains\Management\Services\D07_Payroll\PayrollService::hours($it->overtime_minutes) }}</small>
                                @endif
                            </td>
                            <td class="text-end">
                                <div>{{ \App\Domains\Shared\MoneyService::formatVnd($it->base_amount) }}</div>
                                @if(($it->meta['pay_basis'] ?? '') === 'hourly')
                                    <small class="text-muted">{{ \App\Domains\Shared\MoneyService::formatVnd((int) ($it->meta['hourly_rate'] ?? 0)) }}/giờ</small>
                                @endif
                            </td>
                            <td class="text-end">{{ \App\Domains\Shared\MoneyService::formatVnd($it->overtime_amount) }}</td>
                            <td class="text-end text-nowrap">
                                @forelse(array_filter(['Phụ cấp' => $it->allowance_amount, 'Thưởng' => $it->bonus_amount, 'Tip' => $it->tip_amount]) as $label => $amount)
                                    <div><small class="text-muted">{{ $label }}</small> {{ \App\Domains\Shared\MoneyService::formatVnd($amount) }}</div>
                                @empty
                                    0 ₫
                                @endforelse
                            </td>
                            <td class="text-end text-nowrap">
                                @forelse(array_filter(['Khấu trừ' => $it->deduction_amount, 'Tạm ứng' => $it->advance_amount]) as $label => $amount)
                                    <div class="text-danger"><small class="text-muted">{{ $label }}</small> -{{ \App\Domains\Shared\MoneyService::formatVnd($amount) }}</div>
                                @empty
                                    0 ₫
                                @endforelse
                            </td>
                            <td class="text-end text-nowrap fw-bold">{{ \App\Domains\Shared\MoneyService::formatVnd($it->net_amount) }}</td>
                            <td class="text-end text-nowrap">
                                <div class="text-success">{{ \App\Domains\Shared\MoneyService::formatVnd($it->paid_amount) }}</div>
                                <small class="text-danger">Nợ: {{ \App\Domains\Shared\MoneyService::formatVnd($it->remaining_amount) }}</small>
                            </td>
                            <td class="text-end pe-3">
                                <a class="btn btn-sm btn-light mb-1" href="{{ route('d07.runs.payslip', [$run->id, $it->user_id]) }}">Phiếu lương</a>
                                @if(in_array($run->status, ['approved', 'locked'], true) && $it->remaining_amount > 0)
                                    <form method="post" action="{{ route('d07.runs.pay', $run->id) }}" class="d-inline-flex gap-1 align-items-center">
                                        @csrf
                                        <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                        <input type="hidden" name="user_id" value="{{ $it->user_id }}">
                                        <input class="form-control form-control-sm" style="width:110px" type="number" name="amount" min="1" max="{{ $it->remaining_amount }}" value="{{ $it->remaining_amount }}" required>
                                        <select class="form-select form-select-sm" style="width:105px" name="method">
                                            <option value="cash">Tiền mặt</option>
                                            <option value="transfer">Chuyển khoản</option>
                                        </select>
                                        <button class="btn btn-sm btn-success" type="submit">Trả</button>
                                    </form>
                                    <div class="small text-muted">Tiền mặt tự trừ vào két của ca đang mở.</div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

<div class="card">
    <div class="card-header"><h2 class="h6 mb-0">Lịch sử chi trả lương thuộc kỳ {{ $run->period }}</h2></div>
    @if($run->payments->isEmpty())
        <div class="card-body text-center text-muted py-4">Chưa có dữ liệu thanh toán lương cho kỳ này.</div>
    @else
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Thời gian</th>
                        <th>Nhân viên</th>
                        <th>Phương thức</th>
                        <th class="text-end">Số tiền</th>
                        <th class="pe-3">Ghi chú</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($run->payments as $pm)
                        <tr>
                            <td class="ps-3 font-monospace">{{ \App\Support\VnDate::show($pm->paid_at) }}</td>
                            <td>{{ $pm->display_name }}</td>
                            <td>{{ $paymentMethods[$pm->method] ?? $pm->method }}</td>
                            <td class="text-end fw-semibold">{{ \App\Domains\Shared\MoneyService::formatVnd($pm->amount) }}</td>
                            <td class="pe-3">{{ $pm->note }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
