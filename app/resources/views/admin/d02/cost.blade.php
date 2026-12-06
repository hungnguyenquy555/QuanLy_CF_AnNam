@extends('layouts.metis')
@section('title', 'Giá vốn & lợi nhuận · '.$product->name.' · '.$shop['shop_name'])
@section('topbar', 'Giá vốn & lợi nhuận')
@section('content')
<x-page-header :title="'Giá vốn & lợi nhuận: '.$product->name" :subtitle="'SKU: '.($product->sku ?: '#'.$product->id)" :back="['url' => route('d02.edit', $product->id), 'label' => 'Quay lại sản phẩm']" />

<div class="row g-4">
    <div class="col-md-6">
        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0">Tổng hợp giá vốn & biên lợi nhuận gộp</h2></div>
            <div class="card-body">
                <dl class="row mb-0">
                    <dt class="col-sm-6">Giá bán hiện tại</dt>
                    <dd class="col-sm-6 text-end fw-semibold">{{ \App\Domains\Shared\MoneyService::formatVnd($analysis['price']) }}</dd>

                    <dt class="col-sm-6">Giá vốn ước tính (BOM)</dt>
                    <dd class="col-sm-6 text-end">
                        @if($analysis['estimated_cost'] !== null)
                            {{ \App\Domains\Shared\MoneyService::formatVnd($analysis['estimated_cost']) }}
                        @else
                            <span class="text-muted">chưa có dữ liệu</span>
                        @endif
                    </dd>

                    <dt class="col-sm-6">Giá vốn thực tế bình quân</dt>
                    <dd class="col-sm-6 text-end">
                        @if($analysis['actual_avg_cost'] !== null)
                            {{ \App\Domains\Shared\MoneyService::formatVnd($analysis['actual_avg_cost']) }}
                        @else
                            <span class="text-muted">chưa có dữ liệu</span>
                        @endif
                    </dd>

                    <dt class="col-sm-6">Lợi nhuận gộp / đơn vị</dt>
                    <dd class="col-sm-6 text-end">
                        @if($analysis['gross_profit'] !== null)
                            {{ \App\Domains\Shared\MoneyService::formatVnd($analysis['gross_profit']) }}
                        @else
                            <span class="text-muted">chưa có dữ liệu</span>
                        @endif
                    </dd>

                    <dt class="col-sm-6">Biên lợi nhuận gộp</dt>
                    <dd class="col-sm-6 text-end">
                        @if($analysis['gross_margin_pct'] !== null)
                            <span class="badge bg-primary-subtle text-primary-emphasis">{{ $analysis['gross_margin_pct'] }}%</span>
                        @else
                            <span class="text-muted">chưa có dữ liệu</span>
                        @endif
                    </dd>
                </dl>
            </div>
        </div>
    </div>

    <div class="col-md-6">
        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0">Theo biến thể Size</h2></div>
            @if($analysis['sizes'] === [])
                <div class="card-body text-muted small">Sản phẩm chưa khai báo size.</div>
            @else
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead><tr><th class="ps-3">Size</th><th class="text-end">Giá bán</th><th class="text-end">Giá vốn</th><th class="text-end pe-3">Biên gộp</th></tr></thead>
                        <tbody>
                        @foreach($analysis['sizes'] as $s)
                            <tr>
                                <td class="ps-3">{{ $s['name'] }}</td>
                                <td class="text-end">{{ \App\Domains\Shared\MoneyService::formatVnd($s['price']) }}</td>
                                <td class="text-end">{{ $s['estimated_cost'] !== null ? \App\Domains\Shared\MoneyService::formatVnd($s['estimated_cost']) : 'chưa có dữ liệu' }}</td>
                                <td class="text-end pe-3">{{ $s['gross_margin_pct'] !== null ? $s['gross_margin_pct'].'%' : 'chưa có dữ liệu' }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
</div>
@endsection
