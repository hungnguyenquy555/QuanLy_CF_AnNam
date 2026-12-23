<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <title>Báo cáo chốt ca #{{ $shift->id }}</title>
    <style>
        body { font-family: monospace; width: 72mm; margin: 0 auto; font-size: 12px; }
        h1 { font-size: 14px; text-align: center; margin: 4px 0; }
        table { width: 100%; border-collapse: collapse; }
        td:last-child { text-align: right; }
        .line { border-top: 1px dashed #000; margin: 6px 0; }
        @media print { .no-print { display: none; } }
    </style>
</head>
<body>
@php($money = fn ($v) => $v === null ? '—' : number_format((int) $v, 0, ',', '.'))
<h1>BÁO CÁO CHỐT CA</h1>
<p>{{ $shift->register_name }} · ca #{{ $shift->id }}<br>
Mở: {{ \App\Support\VnDate::show($shift->opened_at) }} ({{ $names['opened_by'] }})<br>
Chốt: {{ \App\Support\VnDate::show($shift->closed_at) }} ({{ $names['closed_by'] }})</p>
<div class="line"></div>
<table>
    <tr><td>Tiền đầu ca</td><td>{{ $money($report['opening'] ?? 0) }}</td></tr>
    @foreach($methods as $code => $label)
        <tr><td>{{ $label }}</td><td>{{ $money($report['sales_by_method'][$code] ?? 0) }}</td></tr>
    @endforeach
    <tr><td>Hoàn tiền</td><td>{{ $money($report['refunds_total'] ?? 0) }}</td></tr>
    <tr><td>Thu khác</td><td>{{ $money($report['other_in'] ?? 0) }}</td></tr>
    <tr><td>Chi trong ca</td><td>{{ $money($report['expense'] ?? 0) }}</td></tr>
    <tr><td>Bàn giao vào / ra</td><td>{{ $money($report['handover_in'] ?? 0) }} / {{ $money($report['handover_out'] ?? 0) }}</td></tr>
</table>
<div class="line"></div>
<table>
    <tr><td><strong>Tiền mặt dự kiến</strong></td><td><strong>{{ $money($report['expected'] ?? 0) }}</strong></td></tr>
    <tr><td>Thực đếm</td><td>{{ $money($shift->counted_cash) }}</td></tr>
    <tr><td>Chênh lệch</td><td>{{ $money($shift->difference) }}</td></tr>
    @if($adjustmentTotals['approved_delta'] !== 0)
        <tr><td>Sau điều chỉnh đã duyệt</td><td>{{ $money($adjustmentTotals['adjusted_difference']) }}</td></tr>
    @endif
</table>
@if($shift->close_note)<p>Lý do: {{ $shift->close_note }}</p>@endif
<div class="line"></div>
<p>Thu ngân ký: ____________<br><br>Quản lý ký: ____________</p>
<button class="no-print" onclick="window.print()">In</button>
</body>
</html>
