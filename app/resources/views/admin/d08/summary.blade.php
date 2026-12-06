@extends('layouts.metis')
@section('title', 'Tổng hợp thu chi · '.$shop['shop_name'])
@section('topbar', 'Tổng hợp thu chi & Đối soát (D08)')

@section('content')
@php $vnd = fn (int $amount): string => \App\Domains\Shared\MoneyService::formatVnd($amount); @endphp

<x-page-header
    title="Báo cáo tổng hợp thu chi & Đối soát (D08.23)"
    subtitle="Chỉ tổng hợp chứng từ đã ghi sổ (posted), tách biệt rõ Dòng tiền (Cash Flow) và Kết quả kinh doanh (P&L)."
    :back="['url' => route('d08.index'), 'label' => 'Về tổng quan D08']"
>
    <a class="btn btn-primary" href="{{ route('d08.summary.export', array_filter($summary['filters'])) }}">
        <i class="bi bi-file-earmark-spreadsheet me-1"></i> Xuất báo cáo CSV (Đã ghi sổ)
    </a>
</x-page-header>

<div class="card mb-4">
    <div class="card-body">
        <form method="get" action="{{ route('d08.summary') }}" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small">Từ ngày</label>
                <input class="form-control form-control-sm" type="date" name="from_date" value="{{ $summary['filters']['from_date'] }}">
            </div>
            <div class="col-md-3">
                <label class="form-label small">Đến ngày</label>
                <input class="form-control form-control-sm" type="date" name="to_date" value="{{ $summary['filters']['to_date'] }}">
            </div>
            <div class="col-md-3">
                <label class="form-label small">Quỹ tiền</label>
                <select class="form-select form-select-sm" name="fund">
                    <option value="">Tất cả quỹ</option>
                    @foreach($funds as $fKey => $fLabel)
                        <option value="{{ $fKey }}" @selected($summary['filters']['fund'] === $fKey)>{{ $fLabel }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3 d-grid">
                <button class="btn btn-sm btn-primary" type="submit">Tổng hợp lại</button>
            </div>
        </form>
    </div>
</div>

@if(! $summary['has_data'])
    <div class="card">
        <div class="card-body text-center text-muted py-5">
            <strong>Chưa có dữ liệu</strong>
            <div class="small mt-1">Chưa có giao dịch đã ghi sổ trong kỳ {{ $summary['filters']['from_date'] }} – {{ $summary['filters']['to_date'] }}.</div>
        </div>
    </div>
@else
    <div class="row g-3 mb-4">
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header"><h2 class="h6 mb-0">1. Báo cáo Dòng tiền (Cash Flow)</h2></div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <tbody>
                            <tr><td class="ps-3">Thu tiền bán hàng POS</td><td class="text-end pe-3 text-success">+{{ $vnd($summary['cash_flow']['pos_in']) }}</td></tr>
                            <tr><td class="ps-3">Thu nhập khác (Đã ghi sổ)</td><td class="text-end pe-3 text-success">+{{ $vnd($summary['cash_flow']['other_income_in']) }}</td></tr>
                            <tr><td class="ps-3">Chủ quán góp vốn</td><td class="text-end pe-3 text-success">+{{ $vnd($summary['cash_flow']['capital_in']) }}</td></tr>
                            <tr class="table-light fw-bold"><td class="ps-3">Tổng tiền vào</td><td class="text-end pe-3 text-success">{{ $vnd($summary['cash_flow']['total_in']) }}</td></tr>

                            <tr><td class="ps-3">Hoàn tiền bán hàng POS</td><td class="text-end pe-3 text-danger">-{{ $vnd($summary['cash_flow']['pos_refund_out']) }}</td></tr>
                            <tr><td class="ps-3">Chi phí hoạt động đã trả</td><td class="text-end pe-3 text-danger">-{{ $vnd($summary['cash_flow']['operating_out']) }}</td></tr>
                            <tr><td class="ps-3">Chi nhập hàng / Trả NCC (Tài sản kho)</td><td class="text-end pe-3 text-danger">-{{ $vnd($summary['cash_flow']['inventory_purchase_out']) }}</td></tr>
                            <tr><td class="ps-3">Chi mua tài sản cố định</td><td class="text-end pe-3 text-danger">-{{ $vnd($summary['cash_flow']['asset_out']) }}</td></tr>
                            <tr><td class="ps-3">Chi trả nợ khác</td><td class="text-end pe-3 text-danger">-{{ $vnd($summary['cash_flow']['debt_payment_out']) }}</td></tr>
                            <tr><td class="ps-3">Chủ quán rút vốn</td><td class="text-end pe-3 text-danger">-{{ $vnd($summary['cash_flow']['capital_out']) }}</td></tr>
                            <tr class="table-light fw-bold"><td class="ps-3">Tổng tiền ra</td><td class="text-end pe-3 text-danger">{{ $vnd($summary['cash_flow']['total_out']) }}</td></tr>
                            <tr class="table-primary fw-bold"><td class="ps-3">Dòng tiền ròng trong kỳ</td><td class="text-end pe-3">{{ $vnd($summary['cash_flow']['net']) }}</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header"><h2 class="h6 mb-0">2. Kết quả kinh doanh ước tính (P&L — Không cộng trùng)</h2></div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <tbody>
                            <tr><td class="ps-3">Doanh thu bán hàng POS (ròng)</td><td class="text-end pe-3 fw-semibold">{{ $vnd($summary['pnl']['sales_revenue']) }}</td></tr>
                            <tr><td class="ps-3">Giá vốn tiêu hao nguyên liệu (COGS)</td><td class="text-end pe-3 text-danger">-{{ $vnd($summary['pnl']['cogs_material']) }}</td></tr>
                            <tr><td class="ps-3">Hao hụt & Hủy sau pha chế</td><td class="text-end pe-3 text-danger">-{{ $vnd($summary['pnl']['waste_cost']) }}</td></tr>
                            <tr class="table-light fw-bold"><td class="ps-3">Lợi nhuận gộp</td><td class="text-end pe-3">{{ $vnd($summary['pnl']['gross_profit']) }}</td></tr>
                            @foreach($summary['pnl']['operating_expenses'] as $natureKey => $amount)
                                <tr>
                                    <td class="ps-4 small">{{ $summary['nature_labels'][$natureKey] ?? $natureKey }}</td>
                                    <td class="text-end pe-3 text-danger">-{{ $vnd($amount) }}</td>
                                </tr>
                            @endforeach
                            <tr class="table-light fw-bold"><td class="ps-3">Tổng chi phí hoạt động</td><td class="text-end pe-3 text-danger">-{{ $vnd($summary['pnl']['operating_expenses_total']) }}</td></tr>
                            <tr><td class="ps-3">Thu nhập khác (Ngoài góp vốn)</td><td class="text-end pe-3 text-success">+{{ $vnd($summary['pnl']['other_income']) }}</td></tr>
                            <tr class="table-success fw-bold"><td class="ps-3">Lợi nhuận hoạt động ước tính</td><td class="text-end pe-3">{{ $vnd($summary['pnl']['operating_profit']) }}</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h2 class="h6 mb-0">Chứng từ đã ghi sổ trong kỳ ({{ $summary['posted_vouchers']->count() }})</h2>
            <span class="small text-muted">Loại trừ {{ $summary['pending_vouchers']->count() }} phiếu chưa ghi sổ</span>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Mã phiếu</th>
                        <th>Ngày PS</th>
                        <th>Danh mục / Bản chất</th>
                        <th>Quỹ</th>
                        <th class="text-end pe-3">Số tiền</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($summary['posted_vouchers'] as $v)
                        <tr>
                            <td class="ps-3 font-monospace">{{ $v->voucher_code }}</td>
                            <td>{{ $v->occurred_date }}</td>
                            <td>{{ $v->category_name }} <small class="text-muted">({{ $v->nature_label }})</small></td>
                            <td>{{ $v->fund_label }}</td>
                            <td class="text-end pe-3 {{ $v->direction === 'in' ? 'text-success' : 'text-danger' }}">
                                {{ $v->direction === 'in' ? '+' : '-' }}{{ $v->amount_formatted }}
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-center text-muted py-4">Chưa có dữ liệu phiếu thu chi đã ghi sổ trong kỳ.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endif
@endsection
