@use('App\Domains\Management\Services\D13_Report\ReportExportService')
@php
    $meta = $report['metadata'];
    $table = app(ReportExportService::class)->buildTable($section, $report);
@endphp
<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $report['section_title'] ?? 'Báo cáo D13' }} · {{ $shop['shop_name'] ?? 'An Nam Cafe' }}</title>
    <style>
        body { font-family: Arial, Helvetica, sans-serif; color: #1f2937; margin: 24px; font-size: 13px; }
        .print-header { border-bottom: 2px solid #111827; padding-bottom: 12px; margin-bottom: 16px; display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; }
        .print-title { font-size: 18px; font-weight: 700; margin: 0 0 4px; }
        .print-meta { font-size: 12px; color: #4b5563; line-height: 1.5; }
        .badge { display: inline-block; padding: 2px 8px; border-radius: 4px; font-size: 11px; font-weight: 600; background: #fef3c7; color: #92400e; }
        .badge-closed { background: #dcfce7; color: #166534; }
        table { width: 100%; border-collapse: collapse; margin-top: 12px; }
        th, td { border: 1px solid #d1d5db; padding: 6px 8px; text-align: left; }
        th { background: #f3f4f6; font-weight: 700; }
        td.num { text-align: right; font-variant-numeric: tabular-nums; }
        .print-actions { margin-bottom: 16px; }
        .btn-print { padding: 6px 14px; font-size: 13px; cursor: pointer; background: #111827; color: #fff; border: none; border-radius: 4px; }
        @media print {
            body { margin: 10mm; }
            .print-actions { display: none !important; }
            table { page-break-inside: auto; }
            tr { page-break-inside: avoid; page-break-after: auto; }
        }
    </style>
</head>
<body>
    <div class="print-actions">
        <button class="btn-print" type="button" onclick="window.print()">In báo cáo / Lưu PDF</button>
    </div>

    <div class="print-header">
        <div>
            <div style="font-weight:700;text-transform:uppercase;font-size:12px;color:#6b7280">{{ $shop['shop_name'] ?? 'An Nam Cafe' }}</div>
            <h1 class="print-title">{{ $report['section_title'] ?? 'Báo cáo' }}</h1>
            <div class="print-meta">
                <div>Kỳ báo cáo: <strong>{{ \App\Support\VnDate::show($meta['from']) }}</strong> đến <strong>{{ \App\Support\VnDate::show($meta['to']) }}</strong> (Múi giờ: {{ $meta['timezone'] }})</div>
                <div>Cơ sở: <strong>{{ $meta['filters']['branch_name'] }}</strong> · Kênh: {{ $meta['filters']['channel_label'] }} · Nguồn: {{ $meta['filters']['source_label'] }}</div>
                <div>Xuất lúc: {{ \App\Support\VnDate::show($meta['generated_at']) }}</div>
            </div>
        </div>
        <div>
            <span class="badge {{ $meta['provisional'] ? '' : 'badge-closed' }}">
                {{ $meta['provisional'] ? 'Tạm tính (chưa chốt)' : 'Đã qua ngày kết thúc kỳ' }}
            </span>
        </div>
    </div>

    <table>
        <thead>
            <tr>
                @foreach($table['headers'] as $h)
                    <th>{{ $h }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach($table['rows'] as $r)
                <tr>
                    @foreach($r as $cell)
                        <td class="{{ is_int($cell) ? 'num' : '' }}">{{ is_int($cell) ? number_format($cell, 0, ',', '.') : $cell }}</td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
