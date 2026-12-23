@extends('layouts.metis')
@section('title', 'Công nợ nhà cung cấp · '.$shop['shop_name'])
@section('topbar', 'Quản lý công nợ')

@section('content')
<x-page-header
    title="Khoản phải trả nhà cung cấp"
    subtitle="Hình thành tự động từ phiếu nhập kho đã post, trừ phiếu trả hàng và các khoản đã thanh toán. Hạn trả lấy theo hạn của đơn mua hoặc điều khoản NCC."
/>

@include('admin.d10._nav')

@php($money = fn (int $v) => \App\Domains\Shared\MoneyService::formatVnd($v))
<div class="row g-3 mb-4">
    <div class="col-md-3"><div class="card h-100"><div class="card-body"><div class="text-muted small">Tổng phải trả NCC</div><div class="h5 mb-0">{{ $money($overview['total_payable']) }}</div></div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body"><div class="text-muted small">NCC cần hoàn lại</div><div class="h5 mb-0">{{ $money($overview['total_receivable']) }}</div></div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body"><div class="text-muted small">Sắp đến hạn</div><div class="h5 mb-0 text-warning">{{ $money($overview['due_soon_amount']) }}</div></div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body"><div class="text-muted small">Quá hạn</div><div class="h5 mb-0 text-danger">{{ $money($overview['overdue_amount']) }}</div></div></div></div>
</div>

<div class="card">
    @php($rows = collect($overview['suppliers'])->filter(fn ($s) => $s['balance']['balance'] !== 0 || $s['balance']['net_purchased'] > 0))
    @if($rows->isEmpty())
        <div class="card-body text-center text-muted py-5"><strong>Chưa có dữ liệu</strong><div class="small mt-1">Chưa có phiếu nhập đã post hay thanh toán nhà cung cấp nào.</div></div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead><tr><th class="ps-3">Nhà cung cấp</th><th class="text-end">Đã nhập (ròng)</th><th class="text-end">Đã trả (ròng)</th><th class="text-end">Dư nợ</th><th>Hạn gần nhất</th><th class="text-end">Quá hạn</th><th class="pe-3">Tình trạng</th></tr></thead>
                <tbody>
                @foreach($rows as $row)
                    <tr>
                        <td class="ps-3"><a href="{{ route('d10.suppliers.show', $row['supplier']->id) }}">{{ $row['supplier']->code }} · {{ $row['supplier']->name }}</a></td>
                        <td class="text-end">{{ $money($row['balance']['net_purchased']) }}</td>
                        <td class="text-end">{{ $money($row['balance']['net_paid']) }}</td>
                        <td class="text-end fw-semibold">{{ $row['balance']['balance_formatted'] }}</td>
                        <td>{{ \App\Support\VnDate::show($row['nearest_due_on'] ?? null) }}</td>
                        <td class="text-end">{{ $money($row['overdue_amount']) }}</td>
                        <td class="pe-3">
                            @switch($row['alert_status'])
                                @case('overdue')<span class="badge bg-danger-subtle text-danger-emphasis">Quá hạn</span>@break
                                @case('due_soon')<span class="badge bg-warning-subtle text-warning-emphasis">Sắp đến hạn</span>@break
                                @case('upcoming')<span class="badge bg-info-subtle text-info-emphasis">Chưa đến hạn</span>@break
                                @default<span class="badge bg-success-subtle text-success-emphasis">Đã tất toán</span>
                            @endswitch
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
