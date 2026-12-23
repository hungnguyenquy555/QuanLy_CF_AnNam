@extends('layouts.metis')
@section('title', ($direction === 'in' ? 'Tiền vào' : 'Tiền ra').' · '.$shop['shop_name'])
@section('topbar', 'Sổ quỹ & dòng tiền')

@section('content')
@php
    $vnd = fn (int $amount): string => \App\Domains\Shared\MoneyService::formatVnd($amount);
    $sources = \App\Domains\Management\Services\D09_Cashbook\CashbookLedgerService::SOURCE_LABELS;
    $papers = ['payment' => 'Lần thu', 'refund' => 'Phiếu hoàn', 'cash_movement' => 'Phiếu két'];
    $reference = fn (string $key): string => preg_match('/^(payment|refund|cash_movement):(\d+)$/', $key, $found) === 1 ? $papers[$found[1]].' #'.$found[2] : $key;
@endphp

<x-page-header :title="$direction === 'in' ? 'Theo dõi tiền vào' : 'Theo dõi tiền ra & hoàn tiền'" subtitle="Chỉ gồm giao dịch đã xác nhận/ghi sổ. Chuyển quỹ nội bộ được đánh dấu riêng." />

@include('admin.d09._nav')
@include('admin.d09._filters')

<div class="card">
    <div class="card-header d-flex justify-content-between">
        <span class="fw-semibold">{{ $rows->count() }} giao dịch</span>
        <span>Tổng (không gồm nội bộ): <strong>{{ $vnd((int) $rows->where('is_internal', false)->sum('amount')) }}</strong></span>
    </div>
    <div class="card-body p-0">
        @if($rows->isEmpty())
            <div class="text-center text-muted py-5"><i class="bi bi-journal-x fs-2 d-block mb-2"></i><strong>Chưa có dữ liệu</strong></div>
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Thời điểm</th><th>Quỹ</th><th>Danh mục</th><th>Diễn giải</th><th>Nguồn</th><th>Tham chiếu</th><th class="text-end">Số tiền</th></tr></thead>
                    <tbody>
                    @foreach($rows as $row)
                        <tr>
                            <td class="small">{{ \App\Support\VnDate::show($row['occurred_at']) }}</td>
                            <td>{{ $funds[$row['fund']] ?? $row['fund'] }}</td>
                            <td>{{ $ledger->categoryLabel($row['category']) }} @if($row['is_internal'])<span class="badge text-bg-info">Nội bộ</span>@endif</td>
                            <td class="small">{{ $row['description'] }}</td>
                            <td class="small">{{ $sources[$row['source']] ?? $row['source'] }}</td>
                            <td class="small">{{ $reference((string) $row['reference']) }}</td>
                            <td class="text-end fw-semibold">{{ $vnd($row['amount']) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
@endsection
