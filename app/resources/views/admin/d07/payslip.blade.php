@extends('layouts.metis')
@section('title', 'Phiếu lương · '.$shop['shop_name'])
@section('topbar', 'Phiếu lương nhân viên')
@section('content')
@php
    $mode = $viewMode ?? 'detail';
    $statusBadges = [
        'draft' => 'bg-secondary-subtle text-secondary-emphasis',
        'approved' => 'bg-info-subtle text-info-emphasis',
        'locked' => 'bg-success-subtle text-success-emphasis',
    ];
@endphp

@if($mode === 'list')
    <x-page-header
        title="Phiếu lương cá nhân của tôi"
        subtitle="Danh sách các kỳ lương đã được phê duyệt hoặc chốt cứng dành riêng cho tài khoản của bạn."
    />

    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h2 class="h6 mb-0">Các kỳ lương của {{ $actor->name }}</h2>
            <span class="badge text-bg-light border">{{ $payslips->count() }} phiếu lương</span>
        </div>
        @if($payslips->isEmpty())
            <div class="card-body text-center text-muted py-5">Chưa có dữ liệu phiếu lương được phê duyệt.</div>
        @else
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th class="ps-3">Kỳ lương</th>
                            <th>Cơ sở</th>
                            <th class="text-end">Giờ công</th>
                            <th class="text-end">Thực lĩnh</th>
                            <th class="text-end">Đã nhận</th>
                            <th class="text-end">Còn phải nhận</th>
                            <th>Trạng thái</th>
                            <th class="text-end pe-3">Xem phiếu</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($payslips as $ps)
                            <tr>
                                <td class="ps-3 font-monospace fw-semibold">{{ $ps->period }}</td>
                                <td>{{ $ps->branch_name ?? 'Cơ sở chính' }}</td>
                                <td class="text-end">{{ \App\Domains\Management\Services\D07_Payroll\PayrollService::hours($ps->worked_minutes) }}{{ $ps->overtime_minutes > 0 ? ' (tăng ca '.\App\Domains\Management\Services\D07_Payroll\PayrollService::hours($ps->overtime_minutes).')' : '' }}</td>
                                <td class="text-end fw-bold">{{ \App\Domains\Shared\MoneyService::formatVnd($ps->net_amount) }}</td>
                                <td class="text-end text-success">{{ \App\Domains\Shared\MoneyService::formatVnd($ps->paid_amount) }}</td>
                                <td class="text-end text-danger">{{ \App\Domains\Shared\MoneyService::formatVnd($ps->remaining_amount) }}</td>
                                <td>
                                    <span class="badge {{ $statusBadges[$ps->run_status] ?? '' }}">
                                        {{ $statuses[$ps->run_status] ?? $ps->run_status }}
                                    </span>
                                </td>
                                <td class="text-end pe-3">
                                    <a class="btn btn-sm btn-outline-primary" href="{{ route('d07.runs.payslip', [$ps->payroll_run_id, $ps->user_id]) }}">
                                        <i class="bi bi-file-earmark-text me-1"></i>Chi tiết
                                    </a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
@else
    <x-page-header
        title="Phiếu lương kỳ {{ $run->period }}"
        subtitle="Nhân viên: {{ $item->display_name }} ({{ $item->employee_code ?? 'U-'.$item->user_id }}) · {{ $run->branch_name ?? 'Cơ sở chính' }}"
        :back="['url' => $canManage ? route('d07.runs.show', $run->id) : route('d07.my-payslips'), 'label' => $canManage ? 'Về bảng lương kỳ' : 'Về danh sách phiếu lương']"
    >
        <span class="badge {{ $statusBadges[$run->status] ?? '' }} fs-6">{{ $statuses[$run->status] ?? $run->status }}</span>
    </x-page-header>

    <div class="row g-4">
        <div class="col-lg-7">
            <div class="card">
                <div class="card-header"><h2 class="h6 mb-0">Bảng kê thu nhập & khấu trừ</h2></div>
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <tbody>
                            <tr>
                                <th class="ps-3">Hình thức tính lương</th>
                                <td class="text-end pe-3">{{ $payBases[$item->meta['pay_basis'] ?? 'hourly'] ?? '' }}</td>
                            </tr>
                            <tr>
                                <th class="ps-3">Giờ công</th>
                                <td class="text-end pe-3">
                                    {{ \App\Domains\Management\Services\D07_Payroll\PayrollService::hours($item->worked_minutes) }}
                                    @if($item->overtime_minutes > 0)
                                        · tăng ca {{ \App\Domains\Management\Services\D07_Payroll\PayrollService::hours($item->overtime_minutes) }} ({{ $item->meta['overtime_multiplier_pct'] ?? 150 }}%)
                                    @endif
                                </td>
                            </tr>
                            <tr>
                                <th class="ps-3">Lương cơ bản</th>
                                <td class="text-end pe-3">{{ \App\Domains\Shared\MoneyService::formatVnd($item->base_amount) }}</td>
                            </tr>
                            <tr>
                                <th class="ps-3">Tiền tăng ca</th>
                                <td class="text-end pe-3">{{ \App\Domains\Shared\MoneyService::formatVnd($item->overtime_amount) }}</td>
                            </tr>
                            <tr>
                                <th class="ps-3">Phụ cấp</th>
                                <td class="text-end pe-3">{{ \App\Domains\Shared\MoneyService::formatVnd($item->allowance_amount) }}</td>
                            </tr>
                            <tr>
                                <th class="ps-3">Tiền thưởng</th>
                                <td class="text-end pe-3">{{ \App\Domains\Shared\MoneyService::formatVnd($item->bonus_amount) }}</td>
                            </tr>
                            <tr>
                                <th class="ps-3">Tiền tip được chia</th>
                                <td class="text-end pe-3">{{ \App\Domains\Shared\MoneyService::formatVnd($item->tip_amount) }}</td>
                            </tr>
                            <tr class="table-light">
                                <th class="ps-3">Tổng thu nhập gộp</th>
                                <td class="text-end pe-3 fw-semibold">{{ \App\Domains\Shared\MoneyService::formatVnd($item->gross_amount) }}</td>
                            </tr>
                            <tr>
                                <th class="ps-3 text-danger">Khấu trừ hợp lệ</th>
                                <td class="text-end pe-3 text-danger">-{{ \App\Domains\Shared\MoneyService::formatVnd($item->deduction_amount) }}</td>
                            </tr>
                            <tr>
                                <th class="ps-3 text-warning">Khấu trừ tạm ứng</th>
                                <td class="text-end pe-3 text-warning">-{{ \App\Domains\Shared\MoneyService::formatVnd($item->advance_amount) }}</td>
                            </tr>
                            <tr class="table-primary">
                                <th class="ps-3 fs-6">Thực lĩnh (Net)</th>
                                <td class="text-end pe-3 fs-6 fw-bold">{{ \App\Domains\Shared\MoneyService::formatVnd($item->net_amount) }}</td>
                            </tr>
                            <tr>
                                <th class="ps-3 text-success">Đã thanh toán</th>
                                <td class="text-end pe-3 text-success fw-semibold">{{ \App\Domains\Shared\MoneyService::formatVnd($item->paid_amount) }}</td>
                            </tr>
                            <tr>
                                <th class="ps-3 text-danger">Còn phải trả</th>
                                <td class="text-end pe-3 text-danger fw-semibold">{{ \App\Domains\Shared\MoneyService::formatVnd($item->remaining_amount) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-lg-5">
            <div class="card">
                <div class="card-header"><h2 class="h6 mb-0">Các lần thanh toán đã ghi nhận</h2></div>
                @if($payments->isEmpty())
                    <div class="card-body text-center text-muted py-4">Chưa có dữ liệu thanh toán cho phiếu lương này.</div>
                @else
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="ps-3">Ngày trả</th>
                                    <th>Hình thức</th>
                                    <th class="text-end pe-3">Số tiền</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($payments as $pm)
                                    <tr>
                                        <td class="ps-3 font-monospace">{{ \App\Support\VnDate::show($pm->paid_at) }}</td>
                                        <td>{{ $paymentMethods[$pm->method] ?? $pm->method }}</td>
                                        <td class="text-end pe-3 fw-semibold">{{ \App\Domains\Shared\MoneyService::formatVnd($pm->amount) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>
    </div>
@endif
@endsection
