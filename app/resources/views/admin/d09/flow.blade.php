@extends('layouts.metis')
@section('title', 'Dòng tiền · '.$shop['shop_name'])
@section('topbar', 'Sổ quỹ & dòng tiền')

@section('content')
@php
    $vnd = fn (int $amount): string => \App\Domains\Shared\MoneyService::formatVnd($amount);
@endphp

<x-page-header :title="$mode === 'daily' ? 'Dòng tiền theo ngày' : 'Dòng tiền theo tháng'" subtitle="Thu/chi không gồm chuyển quỹ nội bộ và số dư đầu kỳ; chuyển nội bộ hiển thị riêng." />

@include('admin.d09._nav')
@include('admin.d09._filters')

@if($mode === 'daily')
    @php $hasData = collect($flow['days'])->contains(fn ($d) => $d['in'] || $d['out'] || $d['internal_in'] || $d['internal_out'] || $d['opening_entries'] || $d['opening']); @endphp
    <div class="card">
        <div class="card-body p-0">
            @if(! $hasData)
                <div class="text-center text-muted py-5"><i class="bi bi-graph-up fs-2 d-block mb-2"></i><strong>Chưa có dữ liệu</strong></div>
            @else
                <table class="table table-sm mb-0">
                    <thead><tr><th>Ngày</th><th class="text-end">Đầu ngày</th><th class="text-end">Thu</th><th class="text-end">Chi</th><th class="text-end">Nội bộ vào</th><th class="text-end">Nội bộ ra</th><th class="text-end">Cuối ngày</th></tr></thead>
                    <tbody>
                    @foreach($flow['days'] as $day)
                        <tr><td>{{ \App\Support\VnDate::show($day['date']) }}</td><td class="text-end">{{ $vnd($day['opening']) }}</td><td class="text-end text-success">{{ $vnd($day['in']) }}</td><td class="text-end text-danger">{{ $vnd($day['out']) }}</td>
                            <td class="text-end text-muted">{{ $vnd($day['internal_in']) }}</td><td class="text-end text-muted">{{ $vnd($day['internal_out']) }}</td><td class="text-end fw-semibold">{{ $vnd($day['closing']) }}</td></tr>
                    @endforeach
                    </tbody>
                    <tfoot><tr class="fw-semibold"><td>Tổng kỳ</td><td class="text-end">{{ $vnd($flow['totals']['opening']) }}</td><td class="text-end">{{ $vnd($flow['totals']['in']) }}</td><td class="text-end">{{ $vnd($flow['totals']['out']) }}</td>
                        <td class="text-end">{{ $vnd($flow['totals']['internal_in']) }}</td><td class="text-end">{{ $vnd($flow['totals']['internal_out']) }}</td><td class="text-end">{{ $vnd($flow['totals']['closing']) }}</td></tr></tfoot>
                </table>
            @endif
        </div>
    </div>
@else
    @if($flow['months'] === [])
        <div class="card"><div class="card-body text-center text-muted py-5"><i class="bi bi-graph-up fs-2 d-block mb-2"></i><strong>Chưa có dữ liệu</strong></div></div>
    @else
        <div class="row g-3">
            <div class="col-lg-6"><div class="card"><div class="card-header fw-semibold">Theo tháng</div><div class="card-body p-0">
                <table class="table table-sm mb-0"><thead><tr><th>Tháng</th><th class="text-end">Thu</th><th class="text-end">Chi</th><th class="text-end">Ròng</th><th class="text-end">Nội bộ</th></tr></thead><tbody>
                @foreach($flow['months'] as $m)
                    <tr><td>{{ $m['month'] }}</td><td class="text-end">{{ $vnd($m['in']) }}</td><td class="text-end">{{ $vnd($m['out']) }}</td><td class="text-end fw-semibold">{{ $vnd($m['net']) }}</td><td class="text-end text-muted">{{ $vnd($m['internal_in']) }}</td></tr>
                @endforeach
                </tbody></table></div></div></div>
            <div class="col-lg-6"><div class="card mb-3"><div class="card-header fw-semibold">Theo quỹ</div><div class="card-body p-0">
                <table class="table table-sm mb-0"><thead><tr><th>Quỹ</th><th class="text-end">Thu</th><th class="text-end">Chi</th></tr></thead><tbody>
                @foreach($flow['by_fund'] as $code => $v)<tr><td><code>{{ $code }}</code> {{ $funds[$code] ?? '' }}</td><td class="text-end">{{ $vnd($v['in']) }}</td><td class="text-end">{{ $vnd($v['out']) }}</td></tr>@endforeach
                </tbody></table></div></div>
                <div class="card"><div class="card-header fw-semibold">Theo danh mục</div><div class="card-body p-0">
                <table class="table table-sm mb-0"><thead><tr><th>Danh mục</th><th class="text-end">Thu</th><th class="text-end">Chi</th></tr></thead><tbody>
                @foreach($flow['by_category'] as $code => $v)<tr><td>{{ $ledger->categoryLabel($code) }}</td><td class="text-end">{{ $vnd($v['in']) }}</td><td class="text-end">{{ $vnd($v['out']) }}</td></tr>@endforeach
                </tbody></table></div></div></div>
        </div>
    @endif
@endif
@endsection
