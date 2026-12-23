@extends('layouts.metis')
@section('title', 'So sánh giá nhà cung cấp · '.$shop['shop_name'])
@section('topbar', 'So sánh giá nhà cung cấp')
@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h4 mb-1">So sánh giá giữa các nhà cung cấp</h1>
        <p class="text-muted small mb-0">Quy đổi chính xác về cùng đơn vị cơ sở bằng bcmath, hiển thị rõ ngày báo giá và thời hạn hiệu lực.</p>
    </div>
</div>

@include('ops.c05._nav')

<form method="get" action="{{ route('c05.compare') }}" class="card mb-4">
    <div class="card-body row g-3 align-items-end">
        <div class="col-md-5">
            <label class="form-label w-100 mb-0">Nguyên liệu cần so sánh
                <select class="form-select" name="ingredient_id" required>
                    @forelse($ingredients as $ing)
                        <option value="{{ $ing->id }}" @selected((int) $selectedIngredientId === (int) $ing->id)>{{ $ing->name }} ({{ $ing->unit }})</option>
                    @empty
                        <option value="">Chưa có dữ liệu nguyên liệu</option>
                    @endforelse
                </select>
            </label>
        </div>
        <div class="col-md-3">
            <label class="form-label w-100 mb-0">Tại ngày hiệu lực
                <input class="form-control" type="date" name="as_of" value="{{ $asOf }}">
            </label>
        </div>
        <div class="col-md-2">
            <button class="btn btn-primary w-100" type="submit">So sánh</button>
        </div>
    </div>
</form>

<div class="card">
    <div class="card-header">
        @if($comparison)
            <h2 class="h6 mb-0">Bảng so sánh: {{ $comparison['ingredient']->name }} (quy về 1 {{ $comparison['ingredient']->unit }} · ngày {{ \App\Support\VnDate::show($comparison['as_of']) }})</h2>
        @else
            <h2 class="h6 mb-0">Bảng so sánh giá</h2>
        @endif
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th>Hạng</th>
                    <th>Nhà cung cấp</th>
                    <th>Mã hàng NCC</th>
                    <th>Quy cách báo giá</th>
                    <th class="text-end">Đơn giá / {{ $comparison['ingredient']->unit ?? 'đơn vị gốc' }}</th>
                    <th class="text-end">Chênh lệch</th>
                    <th>Ngày báo giá</th>
                    <th>Hiệu lực</th>
                    <th>Đánh giá</th>
                </tr>
            </thead>
            <tbody>
                @if($comparison && count($comparison['rows']) > 0)
                    @foreach($comparison['rows'] as $row)
                        <tr class="{{ $row['is_lowest'] ? 'table-success' : '' }}">
                            <td>
                                #{{ $row['rank'] }}
                                @if($row['is_lowest'])<span class="badge bg-success ms-1">Giá tốt nhất</span>@endif
                            </td>
                            <td>
                                <a href="{{ route('c05.show', $row['supplier_id']) }}" class="fw-semibold text-decoration-none">{{ $row['supplier_code'] }} · {{ $row['supplier_name'] }}</a>
                            </td>
                            <td>{{ $row['supplier_sku'] ?: '—' }}</td>
                            <td>{{ $row['input_quantity'] }} {{ $row['purchase_unit'] }} · {{ $row['total_cost_formatted'] }}</td>
                            <td class="text-end fw-bold">{{ $row['unit_price_formatted'] }} ₫/{{ $row['base_unit'] }}</td>
                            <td class="text-end">
                                @if($row['is_lowest'])
                                    <span class="text-success">Thấp nhất</span>
                                @else
                                    +{{ \App\Domains\Operations\Services\C02_Ingredient\IngredientUnitService::formatDecimal($row['diff_from_lowest'], 2) }} ₫
                                    <span class="small text-muted">(+{{ $row['diff_percent'] }}%)</span>
                                @endif
                            </td>
                            <td>{{ \App\Support\VnDate::show($row['quoted_at']) }}</td>
                            <td>{{ $row['effective_from'] }} → {{ $row['effective_to'] ?: 'Không giới hạn' }}</td>
                            <td>
                                @if(($row['evaluation']['count'] ?? 0) > 0)
                                    {{ $row['evaluation']['avg_score'] }}/5
                                @else
                                    <span class="text-muted small">Chưa có dữ liệu</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                @else
                    <tr>
                        <td colspan="9" class="text-center text-muted py-4">Chưa có dữ liệu</td>
                    </tr>
                @endif
            </tbody>
        </table>
    </div>
</div>
@endsection
