@extends('layouts.metis')
@section('title', 'Lịch sử nhập xuất · '.$shop['shop_name'])
@section('topbar', 'Quản lý kho')
@section('content')
@php
    use App\Domains\Operations\Services\C04_Inventory\StockQueryService;
    use App\Domains\Shared\InventoryService;
    use App\Domains\Shared\MoneyService;
@endphp

<x-page-header title="Lịch sử nhập xuất" subtitle="Sổ movement bất biến: nguồn, người thực hiện và số dư tồn sau từng giao dịch.">
    <a class="btn btn-outline-secondary" href="{{ route('c04.export', ['type' => 'movements'] + array_filter($filters)) }}"><i class="bi bi-download me-1"></i>Xuất CSV</a>
</x-page-header>

@include('ops.c04._nav')

<form method="get" action="{{ route('c04.movements') }}" class="d-flex flex-wrap gap-2 mb-3">
    <select class="form-select form-select-sm w-auto" name="ingredient_id" aria-label="Nguyên liệu">
        <option value="">Mọi nguyên liệu</option>
        @foreach($ingredients as $ingredient)
            <option value="{{ $ingredient->id }}" @selected(($filters['ingredient_id'] ?? '') == $ingredient->id)>{{ $ingredient->name }}</option>
        @endforeach
    </select>
    <select class="form-select form-select-sm w-auto" name="warehouse_id" aria-label="Kho">
        <option value="">Mọi kho</option>
        @foreach($warehouses as $warehouse)
            <option value="{{ $warehouse->id }}" @selected(($filters['warehouse_id'] ?? '') == $warehouse->id)>{{ $warehouse->name }}</option>
        @endforeach
    </select>
    <select class="form-select form-select-sm w-auto" name="type" aria-label="Loại">
        <option value="">Mọi loại</option>
        @foreach(StockQueryService::MOVEMENT_LABELS as $code => $label)
            <option value="{{ $code }}" @selected(($filters['type'] ?? '') === $code)>{{ $label }}</option>
        @endforeach
    </select>
    <input class="form-control form-control-sm w-auto" type="date" name="from" value="{{ $filters['from'] ?? '' }}" aria-label="Từ ngày">
    <input class="form-control form-control-sm w-auto" type="date" name="to" value="{{ $filters['to'] ?? '' }}" aria-label="Đến ngày">
    <button class="btn btn-sm btn-outline-primary">Lọc</button>
</form>

<div class="card">
    <div class="card-body p-0">
        @if($movements->isEmpty())
            <div class="empty-state"><strong>Chưa có dữ liệu</strong><span>Chưa có giao dịch kho phù hợp.</span></div>
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Thời gian</th><th>Nguyên liệu</th><th>Loại</th><th class="text-end">Thay đổi</th><th class="text-end">Số dư sau</th>
                            <th>Kho</th><th>Nguồn</th><th>Người thực hiện</th><th>Lý do</th>@if($canCost)<th class="text-end">Giá trị</th>@endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($movements as $movement)
                            <tr>
                                <td>{{ \Illuminate\Support\Carbon::parse($movement->created_at)->format('d/m/Y H:i') }}</td>
                                <td>{{ $movement->ingredient_name }}</td>
                                <td>{{ $movement->type_label }}</td>
                                <td class="text-end {{ $movement->change_milli < 0 ? 'text-danger' : 'text-success' }}">{{ $movement->change_milli < 0 ? '-' : '+' }}{{ InventoryService::format(abs((int) $movement->change_milli)) }} {{ $movement->unit }}</td>
                                <td class="text-end">{{ ((int) $movement->balance_after_milli < 0 ? '-' : '').InventoryService::format(abs((int) $movement->balance_after_milli)) }}</td>
                                <td>{{ $movement->warehouse_name ?? '—' }}</td>
                                <td>{{ $movement->source }}</td>
                                <td>{{ $movement->user_name ?? 'Hệ thống' }}</td>
                                <td>{{ $movement->reason }}</td>
                                @if($canCost)<td class="text-end">{{ MoneyService::formatVnd((int) $movement->value) }}</td>@endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
@endsection
