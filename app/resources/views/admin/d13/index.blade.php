@extends('layouts.metis')
@section('title', ($report['section_title'] ?? 'Báo cáo và thống kê').' · '.($shop['shop_name'] ?? 'An Nam Cafe'))
@section('topbar', 'Báo cáo & Thống kê (D13)')

@use('App\Domains\Management\Services\D13_Report\ReportScope')
@use('App\Domains\Shared\MoneyService')
@php
    $vnd = fn (?int $v): string => $v === null ? ReportScope::EMPTY_MESSAGE : MoneyService::formatVnd($v);
    $meta = $report['metadata'];
    $queryParams = array_filter([
        'period' => $period !== 'custom' ? $period : null,
        'from' => $meta['from'],
        'to' => $meta['to'],
        'channel' => $meta['filters']['channel'],
        'source' => $meta['filters']['source'],
        'branch_id' => $meta['filters']['branch_id'],
    ], fn ($v) => $v !== null && $v !== '');
@endphp

@section('content')
<x-page-header
    :title="$report['section_title'] ?? 'Báo cáo và thống kê'"
    subtitle="Dữ liệu đối chiếu từ giao dịch nguồn · Múi giờ {{ $meta['timezone'] }} · Loại bỏ đơn demo · Phân quyền giá vốn &amp; lợi nhuận tại server."
>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-sm btn-outline-secondary" target="_blank" href="{{ route('d13.print', $queryParams + ['section' => $section] + ($section === 'compare' ? ['compare_from' => $report['period_b']['from'] ?? '', 'compare_to' => $report['period_b']['to'] ?? ''] : [])) }}">
            <i class="bi bi-printer me-1"></i> Bản in / PDF
        </a>
        <a class="btn btn-sm btn-outline-success" href="{{ route('d13.export', $queryParams + ['section' => $section, 'format' => 'xlsx'] + ($section === 'compare' ? ['compare_from' => $report['period_b']['from'] ?? '', 'compare_to' => $report['period_b']['to'] ?? ''] : [])) }}">
            <i class="bi bi-file-earmark-spreadsheet me-1"></i> Xuất Excel (.xlsx)
        </a>
        <a class="btn btn-sm btn-outline-primary" href="{{ route('d13.export', $queryParams + ['section' => $section, 'format' => 'csv'] + ($section === 'compare' ? ['compare_from' => $report['period_b']['from'] ?? '', 'compare_to' => $report['period_b']['to'] ?? ''] : [])) }}">
            <i class="bi bi-filetype-csv me-1"></i> Xuất CSV
        </a>
    </div>
</x-page-header>

<div class="d-flex flex-wrap align-items-center gap-2 mb-3 small">
    <span class="text-muted">Kỳ báo cáo: <strong>{{ $meta['from'] }}</strong> → <strong>{{ $meta['to'] }}</strong></span>
    <span class="text-muted">· Cơ sở: <strong>{{ $meta['filters']['branch_name'] }}</strong></span>
    @if($meta['provisional'])
        <span class="badge bg-warning-subtle text-warning-emphasis">{{ $meta['provisional_note'] }}</span>
    @else
        <span class="badge bg-success-subtle text-success-emphasis">{{ $meta['provisional_note'] }}</span>
    @endif
    <span class="text-muted ms-auto">Nguồn: {{ implode(', ', $meta['sources'] ?: ['—']) }} · Tạo lúc {{ $meta['generated_at'] }}</span>
</div>

<form method="get" action="{{ $section === 'compare' ? route('d13.compare') : ($section === 'overview' ? route('d13.index') : route('d13.section', $section)) }}" class="card card-body mb-3">
    <div class="row g-2 align-items-end">
        <div class="col-6 col-md-2">
            <label class="form-label small mb-1" for="d13-period">Kỳ nhanh</label>
            <select class="form-select form-select-sm" id="d13-period" name="period">
                @foreach($periods as $k => $lbl)
                    <option value="{{ $k }}" @selected($period === $k)>{{ $lbl }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small mb-1" for="d13-from">Từ ngày</label>
            <input class="form-control form-control-sm" type="date" id="d13-from" name="from" value="{{ $meta['from'] }}">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small mb-1" for="d13-to">Đến ngày</label>
            <input class="form-control form-control-sm" type="date" id="d13-to" name="to" value="{{ $meta['to'] }}">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small mb-1" for="d13-channel">Kênh bán</label>
            <select class="form-select form-select-sm" id="d13-channel" name="channel">
                <option value="">Tất cả kênh</option>
                @foreach($channels as $k => $lbl)
                    <option value="{{ $k }}" @selected($meta['filters']['channel'] === $k)>{{ $lbl }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small mb-1" for="d13-source">Nguồn đơn</label>
            <select class="form-select form-select-sm" id="d13-source" name="source">
                <option value="">Tất cả nguồn</option>
                @foreach($sources as $k => $lbl)
                    <option value="{{ $k }}" @selected($meta['filters']['source'] === $k)>{{ $lbl }}</option>
                @endforeach
            </select>
        </div>
        @if(count($branches) > 0)
            <div class="col-6 col-md-2">
                <label class="form-label small mb-1" for="d13-branch">Cơ sở</label>
                <select class="form-select form-select-sm" id="d13-branch" name="branch_id">
                    <option value="">Tất cả cơ sở</option>
                    @foreach($branches as $bid => $bname)
                        <option value="{{ $bid }}" @selected((int) $meta['filters']['branch_id'] === $bid)>{{ $bname }}</option>
                    @endforeach
                </select>
            </div>
        @endif
        @if($section === 'compare')
            <div class="col-6 col-md-2">
                <label class="form-label small mb-1" for="d13-cfrom">Kỳ B từ</label>
                <input class="form-control form-control-sm" type="date" id="d13-cfrom" name="compare_from" value="{{ $report['period_b']['from'] ?? '' }}">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small mb-1" for="d13-cto">Kỳ B đến</label>
                <input class="form-control form-control-sm" type="date" id="d13-cto" name="compare_to" value="{{ $report['period_b']['to'] ?? '' }}">
            </div>
        @endif
        <div class="col-12 col-md-auto">
            <button class="btn btn-sm btn-primary" type="submit">Lọc báo cáo</button>
        </div>
    </div>
    @if($errors->any())
        <div class="alert alert-danger py-2 small mt-2 mb-0">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>
    @endif
</form>

<div class="card card-body mb-4 py-2">
    <div class="d-flex flex-wrap gap-1 small">
        <a class="btn btn-xs {{ $section === 'overview' ? 'btn-primary' : 'btn-outline-secondary' }}" href="{{ route('d13.index', $queryParams) }}">Tổng quan</a>
        <a class="btn btn-xs {{ $section === 'compare' ? 'btn-primary' : 'btn-outline-secondary' }}" href="{{ route('d13.compare', $queryParams) }}">So sánh 2 kỳ (D13.41)</a>
        @foreach($sections as $sKey => $sLabel)
            @continue($sKey === 'overview')
            <a class="btn btn-xs {{ $section === $sKey ? 'btn-primary' : 'btn-outline-secondary' }}" href="{{ route('d13.section', ['section' => $sKey] + $queryParams) }}">{{ $sLabel }}</a>
        @endforeach
    </div>
</div>

@if($section === 'compare')
    <div class="card mb-4">
        <div class="card-header">
            <h2 class="h6 mb-0">So sánh kỳ A ({{ $report['period_a']['from'] }} → {{ $report['period_a']['to'] }}) với kỳ gốc B ({{ $report['period_b']['from'] }} → {{ $report['period_b']['to'] }})</h2>
        </div>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0 small">
                <thead>
                    <tr>
                        <th class="ps-3">Chỉ tiêu</th>
                        <th class="text-end">Kỳ A</th>
                        <th class="text-end">Kỳ gốc B</th>
                        <th class="text-end">Chênh lệch</th>
                        <th class="text-end pe-3">Tỷ lệ thay đổi</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($report['metrics'] as $m)
                    <tr>
                        <td class="ps-3">{{ $m['label'] }}</td>
                        <td class="text-end">{{ $m['unit'] === 'VND' ? $vnd($m['period_a']) : ($m['period_a'] ?? ReportScope::EMPTY_MESSAGE) }}</td>
                        <td class="text-end">{{ $m['unit'] === 'VND' ? $vnd($m['period_b']) : ($m['period_b'] ?? ReportScope::EMPTY_MESSAGE) }}</td>
                        <td class="text-end {{ $m['diff'] < 0 ? 'text-danger' : ($m['diff'] > 0 ? 'text-success' : '') }}">
                            {{ $m['unit'] === 'VND' ? MoneyService::formatVnd($m['diff']) : number_format($m['diff'], 0, ',', '.') }}
                        </td>
                        <td class="text-end pe-3">{{ $m['change_label'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-center text-muted py-3">{{ ReportScope::EMPTY_MESSAGE }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
@elseif($section === 'overview')
    @php
        $s = $report['sales']['summary'];
        $fin = $report['finance'] ?? null;
        $ops = $report['operations'];
        $hr = $report['hr_customer'];
    @endphp
    <div class="row g-3 mb-4">
        <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
            <div class="text-muted small">Doanh thu thuần</div>
            <div class="h5 mb-0">{{ $vnd($s['net_revenue']) }}</div>
            <div class="small text-muted">{{ $s['completed_orders'] }} đơn · TB {{ $vnd($s['average_order_value']) }}</div>
        </div></div></div>
        <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
            <div class="text-muted small">Món bán hợp lệ</div>
            <div class="h5 mb-0">{{ number_format($s['items_sold'], 0, ',', '.') }}</div>
            <div class="small text-muted">Hoàn {{ $s['items_returned'] }} · Hủy {{ $ops['cancellations']['cancelled_quantity'] }}</div>
        </div></div></div>
        <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
            <div class="text-muted small">Khách hàng trong kỳ</div>
            <div class="h5 mb-0">{{ $hr['customers']['active_customers_count'] }}</div>
            <div class="small text-muted">Mới: {{ $hr['customers']['new_customers_count'] }} · Quay lại: {{ $hr['customers']['returning_customers_count'] }}</div>
        </div></div></div>
        <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
            <div class="text-muted small">Đánh giá khách hàng</div>
            <div class="h5 mb-0">{{ $ops['reviews']['average_rating_label'] }}</div>
            <div class="small text-muted">{{ $ops['reviews']['total_count'] }} lượt đánh giá</div>
        </div></div></div>
    </div>

    @if($fin)
        <div class="row g-3 mb-4">
            <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
                <div class="text-muted small">Giá vốn thực tế (COGS)</div>
                <div class="h5 mb-0">{{ $vnd($fin['store_profit']['cogs']) }}</div>
                <div class="small text-muted">Lãi gộp: {{ $vnd($fin['store_profit']['gross_profit']) }}</div>
            </div></div></div>
            <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
                <div class="text-muted small">Lợi nhuận hoạt động</div>
                <div class="h5 mb-0 {{ $fin['store_profit']['operating_profit'] < 0 ? 'text-danger' : '' }}">{{ $vnd($fin['store_profit']['operating_profit']) }}</div>
                <div class="small text-muted">Chi phí HĐ: {{ $vnd($fin['store_profit']['operating_expenses']) }} · Hao hụt: {{ $vnd($fin['store_profit']['waste']) }}</div>
            </div></div></div>
            <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
                <div class="text-muted small">Dòng tiền &amp; Quỹ cuối kỳ</div>
                <div class="h5 mb-0">{{ $vnd($fin['cashflow']['totals']['closing']) }}</div>
                <div class="small text-muted">Ròng kỳ: {{ $vnd($fin['cashflow']['totals']['net']) }}</div>
            </div></div></div>
            <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body">
                <div class="text-muted small">Công nợ &amp; Quỹ lương</div>
                <div class="h6 mb-0">Thu {{ $vnd($fin['debts']['receivable_total']) }} · Trả {{ $vnd($fin['debts']['payable_total']) }}</div>
                <div class="small text-muted">Quỹ lương kỳ: {{ $vnd($hr['payroll']['total_net'] ?? 0) }}</div>
            </div></div></div>
        </div>
    @endif

    <div class="row g-3 mb-4">
        <div class="col-lg-6"><div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Doanh thu theo kênh bán &amp; nguồn đơn</h2></div>
            <div class="table-responsive"><table class="table table-sm mb-0 small">
                <thead><tr><th class="ps-3">Kênh / Nguồn</th><th class="text-end">Đơn</th><th class="text-end pe-3">Doanh thu thuần</th></tr></thead>
                <tbody>
                    @foreach($report['sales']['by_channel'] as $c)
                        <tr><td class="ps-3">Kênh: {{ $c['label'] }}</td><td class="text-end">{{ $c['orders'] }}</td><td class="text-end pe-3">{{ $vnd($c['net_revenue']) }}</td></tr>
                    @endforeach
                    @foreach($report['sales']['by_source'] as $src)
                        <tr class="table-light"><td class="ps-3">Nguồn: {{ $src['label'] }}</td><td class="text-end">{{ $src['orders'] }}</td><td class="text-end pe-3">{{ $vnd($src['net_revenue']) }}</td></tr>
                    @endforeach
                </tbody>
            </table></div>
        </div></div>
        <div class="col-lg-6"><div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Thực thu theo phương thức thanh toán</h2></div>
            @if(empty($ops['payment_methods']['rows']))
                <div class="card-body text-center text-muted py-4">{{ ReportScope::EMPTY_MESSAGE }}</div>
            @else
                <div class="table-responsive"><table class="table table-sm mb-0 small">
                    <thead><tr><th class="ps-3">Phương thức</th><th class="text-end">Thu</th><th class="text-end">Hoàn</th><th class="text-end pe-3">Thực thu ròng</th></tr></thead>
                    <tbody>
                    @foreach($ops['payment_methods']['rows'] as $pm)
                        <tr><td class="ps-3">{{ $pm['label'] }}</td><td class="text-end">{{ $vnd($pm['collected']) }}</td><td class="text-end">{{ $vnd($pm['refunded']) }}</td><td class="text-end pe-3 fw-semibold">{{ $vnd($pm['net']) }}</td></tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </div></div>
    </div>
@else
    @php $d = $report['data']; @endphp
    <div class="card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h2 class="h6 mb-0">{{ $report['section_title'] }}</h2>
            <span class="small text-muted">Xuất CSV/Excel theo bộ lọc ở góc phải trên</span>
        </div>
        <div class="card-body p-0">
            @php
                $table = app(\App\Domains\Management\Services\D13_Report\ReportExportService::class)->buildTable($section, $report);
            @endphp
            <div class="table-responsive">
                <table class="table table-sm table-striped align-middle mb-0 small">
                    <thead>
                        <tr>
                            @foreach($table['headers'] as $h)
                                <th class="{{ $loop->first ? 'ps-3' : '' }}">{{ $h }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($table['rows'] as $r)
                            <tr>
                                @foreach($r as $cell)
                                    <td class="{{ $loop->first ? 'ps-3' : '' }}">{{ is_int($cell) ? number_format($cell, 0, ',', '.') : $cell }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@endif

<div class="alert alert-light border small text-muted mb-0">
    <strong>D13.45 — Gửi báo cáo định kỳ tự động:</strong> Tạm hoãn / đang chờ hạ tầng cấu hình lịch gửi định kỳ &amp; hàng đợi email (xem <code>docs/contract-requests/D13.md</code>).
</div>
@endsection
