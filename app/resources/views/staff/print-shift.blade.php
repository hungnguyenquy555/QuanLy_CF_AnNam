<!doctype html>
<html lang="vi"><head><meta charset="utf-8"><title>Báo cáo ca #{{ $shift->id }}</title>
<style>body{font:15px/1.6 Arial,sans-serif;max-width:700px;margin:30px auto;padding:16px}table{width:100%;border-collapse:collapse}td{padding:8px;border-bottom:1px solid #ddd}td:last-child{text-align:right}@media print{button{display:none}}</style></head>
<body>
<button onclick="window.print()">In báo cáo / Lưu PDF</button>
<h1>{{ $shop['shop_name'] }}</h1><h2>Báo cáo chốt ca #{{ $shift->id }}</h2>
<p>{{ $shift->opened_at }} – {{ $shift->closed_at }}</p>
<table>
@foreach(['opening' => 'Tiền đầu ca', 'cash_sales' => 'Thu tiền mặt', 'transfer_sales' => 'Thu chuyển khoản', 'cash_refunds' => 'Hoàn tiền mặt', 'transfer_refunds' => 'Hoàn chuyển khoản', 'cash_in' => 'Thu ngoài bán hàng', 'cash_out' => 'Chi tiền mặt', 'expected' => 'Tiền mặt dự kiến'] as $key => $label)
<tr><td>{{ $label }}</td><td>{{ number_format($summary[$key], 0, ',', '.') }} ₫</td></tr>
@endforeach
<tr><td>Thực đếm</td><td>{{ number_format($shift->counted_cash,0,',','.') }} ₫</td></tr>
<tr><td>Chênh lệch</td><td>{{ number_format($shift->difference,0,',','.') }} ₫</td></tr>
</table>
<p>Lý do chênh lệch {{ $shift->close_note ?: 'Khớp quỹ' }}</p>
</body></html>
