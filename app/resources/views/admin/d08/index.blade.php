@extends('layouts.metis')
@section('title', 'Quản lý thu chi · '.$shop['shop_name'])
@section('topbar', 'Quản lý thu chi')

@section('content')
@php
    $vnd = fn (int $amount): string => \App\Domains\Shared\MoneyService::formatVnd($amount);
    $statusBadges = [
        'draft' => 'bg-secondary-subtle text-secondary-emphasis',
        'pending_approval' => 'bg-warning-subtle text-warning-emphasis',
        'posted' => 'bg-success-subtle text-success-emphasis',
        'rejected' => 'bg-danger-subtle text-danger-emphasis',
    ];
@endphp

<x-page-header
    title="Quản lý thu chi & Đối soát tài chính"
    subtitle="Tách riêng tiền thực thu thực chi, lãi lỗ và vốn góp, nhập kho; tiền bán hàng không bị cộng hai lần."
>
    <a class="btn btn-primary" href="{{ route('d08.vouchers.index') }}">
        <i class="bi bi-receipt me-1"></i> Phiếu thu / chi
    </a>
    <a class="btn btn-outline-secondary" href="{{ route('d08.categories.index') }}">
        <i class="bi bi-tags me-1"></i> Danh mục
    </a>
    <a class="btn btn-outline-secondary" href="{{ route('d08.recurring.index') }}">
        <i class="bi bi-arrow-repeat me-1"></i> Định kỳ
        @if($dueRecurring->count() > 0)
            <span class="badge text-bg-warning ms-1">{{ $dueRecurring->count() }}</span>
        @endif
    </a>
    <a class="btn btn-outline-primary" href="{{ route('d08.summary', $summary['filters']) }}">
        <i class="bi bi-bar-chart-steps me-1"></i> Tổng hợp & Xuất CSV
    </a>
</x-page-header>

<div class="card mb-4">
    <div class="card-body">
        <form method="get" action="{{ route('d08.index') }}" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small" for="d08-from">Từ ngày</label>
                <input class="form-control form-control-sm" id="d08-from" type="date" name="from_date" value="{{ $summary['filters']['from_date'] }}">
            </div>
            <div class="col-md-3">
                <label class="form-label small" for="d08-to">Đến ngày</label>
                <input class="form-control form-control-sm" id="d08-to" type="date" name="to_date" value="{{ $summary['filters']['to_date'] }}">
            </div>
            <div class="col-md-3">
                <label class="form-label small" for="d08-fund">Quỹ tiền</label>
                <select class="form-select form-select-sm" id="d08-fund" name="fund">
                    <option value="">Tất cả quỹ (Tiền mặt + Ngân hàng)</option>
                    @foreach($funds as $fundKey => $fundLabel)
                        <option value="{{ $fundKey }}" @selected($summary['filters']['fund'] === $fundKey)>{{ $fundLabel }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button class="btn btn-sm btn-primary flex-grow-1" type="submit">Xem đối soát</button>
                <a class="btn btn-sm btn-outline-secondary" href="{{ route('d08.summary.export', array_filter($summary['filters'])) }}">
                    <i class="bi bi-download"></i> CSV
                </a>
            </div>
        </form>
    </div>
</div>

@if(! $canFullManage)
    <div class="alert alert-info mb-4">
        <i class="bi bi-shield-check me-2"></i>
        Vai trò Quản lý được phép tạo phiếu nháp và tự ghi sổ phiếu thu/chi tối đa <strong>{{ $vnd($managerLimit) }}</strong> (trừ góp/rút vốn). Các khoản vượt hạn mức tự động chuyển <strong>Chờ duyệt</strong> để Chủ quán hoặc Kế toán phê duyệt.
    </div>
@endif

@if(! $summary['has_data'] && $recentVouchers->isEmpty())
    <div class="card mb-4">
        <div class="card-body text-center text-muted py-5">
            <i class="bi bi-journal-x fs-2 d-block mb-2"></i>
            <strong>Chưa có dữ liệu</strong>
            <div class="small mt-1">Chưa phát sinh giao dịch bán hàng POS, tiêu hao kho hoặc phiếu thu chi trong kỳ {{ \App\Support\VnDate::show($summary['filters']['from_date']) }} – {{ \App\Support\VnDate::show($summary['filters']['to_date']) }}.</div>
        </div>
    </div>
@else
    <div class="row g-3 mb-4">
        <div class="col-md-6 col-xl-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="small text-muted">Dòng tiền vào (Đã chốt)</div>
                    <div class="fs-4 fw-bold text-success">{{ $vnd($summary['cash_flow']['total_in']) }}</div>
                    <div class="small text-muted mt-1">POS: {{ $vnd($summary['cash_flow']['pos_in']) }} · Khác: {{ $vnd($summary['cash_flow']['other_income_in']) }} · Góp vốn: {{ $vnd($summary['cash_flow']['capital_in']) }}</div>
                </div>
            </div>
        </div>
        <div class="col-md-6 col-xl-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="small text-muted">Dòng tiền ra (Đã chốt)</div>
                    <div class="fs-4 fw-bold text-danger">{{ $vnd($summary['cash_flow']['total_out']) }}</div>
                    <div class="small text-muted mt-1">Vận hành: {{ $vnd($summary['cash_flow']['operating_out']) }} · Nhập kho/TS: {{ $vnd($summary['cash_flow']['inventory_purchase_out'] + $summary['cash_flow']['asset_out']) }} · Rút vốn: {{ $vnd($summary['cash_flow']['capital_out']) }}</div>
                </div>
            </div>
        </div>
        <div class="col-md-6 col-xl-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="small text-muted">Doanh thu bán hàng</div>
                    <div class="fs-4 fw-bold text-primary">{{ $vnd($summary['pnl']['sales_revenue']) }}</div>
                    <div class="small text-muted mt-1">Thu POS: {{ $vnd($summary['pnl']['pos_gross_collected']) }} − Hoàn tiền: {{ $vnd($summary['pnl']['pos_refunds']) }}</div>
                </div>
            </div>
        </div>
        <div class="col-md-6 col-xl-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="small text-muted">Lợi nhuận hoạt động ước tính</div>
                    <div class="fs-4 fw-bold {{ $summary['pnl']['operating_profit'] >= 0 ? 'text-success' : 'text-danger' }}">{{ $vnd($summary['pnl']['operating_profit']) }}</div>
                    <div class="small text-muted mt-1">Lãi gộp: {{ $vnd($summary['pnl']['gross_profit']) }} − Chi phí HĐ: {{ $vnd($summary['pnl']['operating_expenses_total']) }}</div>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h2 class="h6 mb-0">Dòng tiền theo từng quỹ</h2>
                    <span class="badge text-bg-light border">Ròng: {{ $vnd($summary['cash_flow']['net']) }}</span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th class="ps-3">Quỹ</th>
                                <th class="text-end">Tiền vào</th>
                                <th class="text-end">Tiền ra</th>
                                <th class="text-end pe-3">Chênh lệch ròng</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td class="ps-3">Quỹ tiền mặt</td>
                                <td class="text-end text-success">{{ $vnd($summary['cash_flow']['by_fund']['cash']['in']) }}</td>
                                <td class="text-end text-danger">{{ $vnd($summary['cash_flow']['by_fund']['cash']['out']) }}</td>
                                <td class="text-end pe-3 fw-semibold">{{ $vnd($summary['cash_flow']['by_fund']['cash']['net']) }}</td>
                            </tr>
                            <tr>
                                <td class="ps-3">Tài khoản ngân hàng</td>
                                <td class="text-end text-success">{{ $vnd($summary['cash_flow']['by_fund']['bank']['in']) }}</td>
                                <td class="text-end text-danger">{{ $vnd($summary['cash_flow']['by_fund']['bank']['out']) }}</td>
                                <td class="text-end pe-3 fw-semibold">{{ $vnd($summary['cash_flow']['by_fund']['bank']['net']) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h2 class="h6 mb-0">Khoản không tính vào doanh thu, chi phí</h2>
                    <span class="badge bg-info-subtle text-info-emphasis">Chỉ ảnh hưởng dòng tiền / tài sản</span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <tbody>
                            <tr>
                                <td class="ps-3">Chủ quán góp vốn (Không tính doanh thu)</td>
                                <td class="text-end pe-3 fw-semibold text-success">{{ $vnd($summary['non_pnl']['capital_in']) }}</td>
                            </tr>
                            <tr>
                                <td class="ps-3">Chủ quán rút vốn (Không tính chi phí)</td>
                                <td class="text-end pe-3 fw-semibold text-danger">{{ $vnd($summary['non_pnl']['capital_out']) }}</td>
                            </tr>
                            <tr>
                                <td class="ps-3">Chi nhập hàng / Trả NCC (Tài sản kho)</td>
                                <td class="text-end pe-3 fw-semibold">{{ $vnd($summary['non_pnl']['inventory_purchase_paid']) }}</td>
                            </tr>
                            <tr>
                                <td class="ps-3">Mua sắm tài sản cố định</td>
                                <td class="text-end pe-3 fw-semibold">{{ $vnd($summary['non_pnl']['asset_paid']) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
@endif

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Phiếu thu chi gần đây trong kỳ</h2>
        <span class="small text-muted">{{ $summary['pending_vouchers']->count() }} phiếu nháp/chờ duyệt chưa vào sổ quỹ</span>
    </div>
    @if($recentVouchers->isEmpty())
        <div class="card-body text-center text-muted py-4">Chưa có dữ liệu phiếu thu chi trong kỳ.</div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Mã phiếu</th>
                        <th>Ngày</th>
                        <th>Danh mục / Bản chất</th>
                        <th>Quỹ</th>
                        <th class="text-end">Số tiền</th>
                        <th>Trạng thái</th>
                        <th class="text-end pe-3">Chi tiết</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($recentVouchers as $v)
                    <tr>
                        <td class="ps-3">
                            <span class="font-monospace fw-semibold">{{ $v->voucher_code }}</span>
                            @if($v->reversal_of_code)
                                <div class="small text-muted">Đảo/bù: {{ $v->reversal_of_code }}</div>
                            @endif
                        </td>
                        <td>{{ \App\Support\VnDate::show($v->occurred_date) }}</td>
                        <td>
                            <div>{{ $v->category_name }}</div>
                            <small class="text-muted">{{ $v->description }}</small>
                        </td>
                        <td>{{ $v->fund_label }}</td>
                        <td class="text-end fw-semibold {{ $v->direction === 'in' ? 'text-success' : 'text-danger' }}">
                            {{ $v->direction === 'in' ? '+' : '-' }}{{ $v->amount_formatted }}
                        </td>
                        <td>
                            <span class="badge {{ $statusBadges[$v->status] ?? 'text-bg-light' }}">{{ $v->status_label }}</span>
                        </td>
                        <td class="text-end pe-3">
                            <a class="btn btn-sm btn-outline-secondary" href="{{ route('d08.vouchers.index', ['q' => $v->voucher_code]) }}">Mở</a>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
