@extends('layouts.metis')
@section('title', 'Trợ lý cuối ngày · '.$shop['shop_name'])
@section('topbar', 'Trợ lý cuối ngày')

@php
    $vnd = fn (int $amount): string => \App\Domains\Shared\MoneyService::formatVnd($amount);
    $sales = $facts['sales'];
    $latestOutput = session('f10_latest_output', $offlineBrief);
    $latestSource = session('f10_latest_source', 'rules');
    $sourceLabel = match ($latestSource) {
        'gemini' => 'Gemini AI ('.$geminiModel.')',
        'rules_fallback' => 'Quy tắc nội bộ (dự phòng)',
        default => 'Quy tắc nội bộ (Offline)',
    };
@endphp

@section('content')
<x-page-header
    title="Trợ lý cuối ngày"
    subtitle="Tổng hợp doanh thu, ca két, bất thường và gợi ý nhập hàng sáng mai. Số liệu do hệ thống tính chuẩn xác, không gửi thông tin cá nhân khách hàng ra ngoài."
>
    <form method="get" action="{{ route('f10.index') }}" class="d-flex gap-2 align-items-center">
        <input class="form-control form-control-sm" type="date" name="date" value="{{ $date }}" max="{{ now()->toDateString() }}" aria-label="Chọn ngày">
        <button class="btn btn-sm btn-outline-primary text-nowrap" type="submit">Xem ngày</button>
    </form>
</x-page-header>

@if(session('warning'))
    <div class="alert alert-warning py-2 small" role="alert">{{ session('warning') }}</div>
@endif

<div class="d-flex flex-wrap gap-2 mb-3 align-items-center">
    @if($geminiEnabled)
        <span class="badge bg-success-subtle text-success-emphasis"><i class="bi bi-stars me-1"></i>Gemini API đã bật ({{ $geminiModel }})</span>
    @else
        <span class="badge bg-secondary-subtle text-secondary-emphasis"><i class="bi bi-shield-check me-1"></i>Chế độ Offline (quy tắc nội bộ, không gửi dữ liệu ra ngoài)</span>
    @endif
    <span class="small text-muted">Tự động tổng hợp lúc 22:00 mỗi ngày khi bộ hẹn giờ đang chạy.</span>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Doanh thu thuần</div>
        <div class="h5 mb-0">{{ $vnd((int) $sales['net_revenue']) }}</div>
        <div class="small text-muted">{{ $sales['completed_orders'] }} đơn · {{ $sales['items_sold'] }} món</div>
    </div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Ca két &amp; chấm công</div>
        <div class="h5 mb-0">{{ $facts['shifts']['closed_count'] }} đã chốt / {{ $facts['shifts']['open_count'] }} mở</div>
        <div class="small text-muted">Chưa ra ca: {{ $facts['open_attendance_count'] }} · Lệch két: {{ count($facts['shifts']['mismatched']) }}</div>
    </div></div></div>
    @if($canViewCost && isset($facts['finance']))
        <div class="col-md-3"><div class="card h-100"><div class="card-body">
            <div class="text-muted small">Lãi gộp / Lãi hoạt động</div>
            <div class="h5 mb-0 text-success">{{ $vnd((int) $facts['finance']['gross_profit']) }}</div>
            <div class="small text-muted">Hoạt động: {{ $vnd((int) $facts['finance']['operating_profit']) }}</div>
        </div></div></div>
        <div class="col-md-3"><div class="card h-100"><div class="card-body">
            <div class="text-muted small">Tổng quỹ &amp; công nợ</div>
            <div class="h5 mb-0">{{ $vnd((int) $facts['finance']['balances_total']) }}</div>
            <div class="small text-muted">Nợ quá hạn: {{ $facts['finance']['overdue_debts_count'] }} ({{ $vnd((int) $facts['finance']['overdue_debts_total']) }})</div>
        </div></div></div>
    @else
        <div class="col-md-6"><div class="card h-100"><div class="card-body">
            <div class="text-muted small">Món bán chạy nhất</div>
            @if(!empty($facts['top_products']))
                <div class="small">{{ implode(' · ', array_map(fn ($p) => $p['name'].' ('.$p['quantity'].')', array_slice($facts['top_products'], 0, 3))) }}</div>
            @else
                <div class="small text-muted">Chưa có dữ liệu</div>
            @endif
        </div></div></div>
    @endif
</div>

<div class="row g-3 mb-4">
    <div class="col-lg-7">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h2 class="h6 mb-0"><i class="bi bi-chat-square-text me-2"></i>Bản tin cuối ngày (sẵn sàng gửi Zalo)</h2>
                <div class="d-flex align-items-center gap-2">
                    <span class="badge bg-info-subtle text-info-emphasis">{{ $sourceLabel }}</span>
                    <button class="btn btn-sm btn-outline-secondary" type="button" id="f10-copy-btn">
                        <i class="bi bi-clipboard me-1"></i>Sao chép
                    </button>
                </div>
            </div>
            <div class="card-body">
                <pre id="f10-brief-text" class="bg-body-tertiary rounded p-3 mb-3 small" style="white-space: pre-wrap; font-family: inherit;">{{ $latestOutput }}</pre>
                <form method="post" action="{{ route('f10.brief') }}" class="row g-2">
                    @csrf
                    <input type="hidden" name="date" value="{{ $date }}">
                    <div class="col-md-8">
                        <input class="form-control form-control-sm" name="question" maxlength="500" placeholder="Hỏi thêm về số liệu ngày này (tùy chọn, dùng với Gemini API)">
                    </div>
                    <div class="col-md-4">
                        <select class="form-select form-select-sm" name="mode" aria-label="Chế độ tạo bản tin">
                            <option value="auto">{{ $geminiEnabled ? 'Tự động (Gemini + dự phòng)' : 'Quy tắc nội bộ (Offline)' }}</option>
                            <option value="rules">Chỉ quy tắc nội bộ (Offline)</option>
                        </select>
                    </div>
                    <div class="col-12">
                        <button class="btn btn-sm btn-primary" type="submit">
                            <i class="bi bi-stars me-1"></i>Tạo &amp; lưu bản tin
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-exclamation-triangle me-2"></i>Cảnh báo &amp; bất thường</h2></div>
            <div class="card-body">
                @if(empty($facts['anomalies']))
                    <div class="text-muted small text-center py-3">Không phát hiện bất thường trong ngày.</div>
                @else
                    <ul class="list-group list-group-flush small">
                        @foreach($facts['anomalies'] as $item)
                            <li class="list-group-item px-0 d-flex align-items-start gap-2">
                                <span class="badge bg-{{ $item['level'] === 'danger' ? 'danger' : 'warning' }}-subtle text-{{ $item['level'] === 'danger' ? 'danger' : 'warning' }}-emphasis">!</span>
                                <span>{{ $item['title'] }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-basket me-2"></i>Gợi ý nhập hàng cho sáng mai</h2></div>
    @if(empty($facts['restock_suggestions']))
        <div class="card-body text-center text-muted small py-4">Kho nguyên liệu ổn định, chưa có mặt hàng nào cần nhập gấp.</div>
    @else
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th class="ps-3">Nguyên liệu</th><th class="text-end">Khả dụng</th><th class="text-end">TB tiêu hao / ngày</th><th class="text-end">Gợi ý mua thêm</th><th class="pe-3">Lý do</th></tr></thead>
                <tbody>
                @foreach($facts['restock_suggestions'] as $row)
                    <tr>
                        <td class="ps-3 fw-semibold">{{ $row['name'] }}</td>
                        <td class="text-end">{{ $row['available'] }} {{ $row['unit'] }}</td>
                        <td class="text-end">{{ $row['daily_avg'] }} {{ $row['unit'] }}</td>
                        <td class="text-end text-primary fw-semibold">{{ $row['suggested_buy'] }} {{ $row['unit'] }}</td>
                        <td class="pe-3 small text-muted">{{ $row['reason'] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

<div class="card">
    <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-clock-history me-2"></i>Lịch sử báo cáo gần đây</h2></div>
    @if($history->isEmpty())
        <div class="card-body text-center text-muted small py-4">Chưa có bản tin nào được lưu.</div>
    @else
        <ul class="list-group list-group-flush">
            @foreach($history as $item)
                <li class="list-group-item">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-1">
                        <strong class="small">{{ $item->report_date ? \App\Support\VnDate::show($item->report_date) : '—' }} · {{ $item->kind === 'daily_qa' ? 'Hỏi đáp' : 'Báo cáo ngày' }}</strong>
                        <span class="small text-muted">{{ $item->source === 'gemini' ? 'Gemini AI' : ($item->source === 'rules_fallback' ? 'Dự phòng Offline' : 'Offline') }} · {{ $item->creator_name }} · {{ \Carbon\Carbon::parse($item->created_at)->format('d/m H:i') }}</span>
                    </div>
                    <div class="small" style="white-space: pre-wrap;">{{ $item->output }}</div>
                </li>
            @endforeach
        </ul>
    @endif
</div>

<script>
document.getElementById('f10-copy-btn')?.addEventListener('click', function () {
    const el = document.getElementById('f10-brief-text');
    if (!el) return;
    navigator.clipboard?.writeText(el.textContent || '').then(() => {
        const btn = document.getElementById('f10-copy-btn');
        if (!btn) return;
        const old = btn.innerHTML;
        btn.innerHTML = '<i class="bi bi-check2 me-1"></i>Đã chép';
        setTimeout(() => { btn.innerHTML = old; }, 1800);
    });
});
</script>
@endsection
