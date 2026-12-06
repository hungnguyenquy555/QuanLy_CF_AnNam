@extends('layouts.metis')
@section('title', 'Trả hàng nhà cung cấp · '.$shop['shop_name'])
@section('topbar', 'Trả hàng NCC')
@section('content')
@php
    use App\Domains\Shared\InventoryService;
    use App\Domains\Shared\MoneyService;

    $qty = fn (int $milli): string => InventoryService::format($milli);
@endphp

<x-page-header title="Trả hàng nhà cung cấp (C06.13)" subtitle="Xuất trả theo đúng lô của phiếu nhập gốc, giảm tồn kho và giảm công nợ nhà cung cấp.">
    <a class="btn btn-outline-secondary" href="{{ route('c06.index') }}">Về đơn mua hàng</a>
</x-page-header>

@include('ops.c06._nav')

@if($access['manage'])
    <div class="card mb-3">
        <div class="card-header"><h2 class="h6 mb-0">Lập phiếu trả hàng theo lô gốc</h2></div>
        <div class="card-body">
            @if($returnableLots->isEmpty())
                <div class="empty-state">
                    <strong>Chưa có dữ liệu</strong>
                    <span>Chưa có lô hàng đã nhập nào còn tồn để trả nhà cung cấp.</span>
                </div>
            @else
                <form method="post" action="{{ route('c06.returns.store') }}" class="row g-3">
                    @csrf
                    <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                    <div class="col-md-4">
                        <label class="form-label w-100">Nhà cung cấp
                            <select class="form-select" name="supplier_id" required>
                                @foreach($suppliers as $supplier)
                                    <option value="{{ $supplier->id }}">{{ $supplier->code }} · {{ $supplier->name }}</option>
                                @endforeach
                            </select>
                        </label>
                    </div>
                    <div class="col-md-5">
                        <label class="form-label w-100">Lô hàng gốc đã nhập
                            <select class="form-select" name="lines[0][stock_lot_id]" required>
                                @foreach($returnableLots as $lot)
                                    <option value="{{ $lot->id }}">
                                        {{ $lot->supplier_name }} · {{ $lot->ingredient_name }} · Lô {{ $lot->code }} (còn {{ $qty((int) $lot->quantity_milli) }} {{ $lot->unit }})
                                    </option>
                                @endforeach
                            </select>
                        </label>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label w-100">Số lượng trả
                            <input class="form-control" type="number" step="0.001" min="0.001" name="lines[0][quantity]" required>
                        </label>
                    </div>
                    <div class="col-md-9">
                        <label class="form-label w-100">Lý do trả hàng
                            <input class="form-control" name="reason" maxlength="200" required placeholder="Ví dụ: Hàng ẩm mốc, sai quy cách">
                        </label>
                    </div>
                    <div class="col-md-3 d-flex align-items-end">
                        <button class="btn btn-primary w-100" type="submit">Ghi sổ trả hàng NCC</button>
                    </div>
                </form>
            @endif
        </div>
    </div>
@endif

<div class="card">
    <div class="card-header"><h2 class="h6 mb-0">Lịch sử phiếu trả hàng nhà cung cấp</h2></div>
    <div class="card-body p-0">
        @if($returns->isEmpty())
            <div class="empty-state">
                <strong>Chưa có dữ liệu</strong>
                <span>Chưa có phiếu trả hàng nhà cung cấp nào.</span>
            </div>
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Phiếu</th>
                            <th>Nhà cung cấp</th>
                            <th>Kho</th>
                            <th>Lý do & chi tiết lô trả</th>
                            @if($canViewFinance)<th class="text-end">Giá trị trả</th>@endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($returns as $doc)
                            <tr>
                                <td class="fw-semibold">#{{ $doc->id }}</td>
                                <td>{{ $doc->supplier_name }}</td>
                                <td>{{ $doc->warehouse_name }}</td>
                                <td class="small">
                                    <div>{{ $doc->reason }}</div>
                                    @foreach($doc->lines as $dl)
                                        <div class="text-muted">{{ $dl->ingredient_name }} · {{ $qty((int) $dl->quantity_milli) }} {{ $dl->unit }} · Lô {{ $dl->lot_code }}</div>
                                    @endforeach
                                </td>
                                @if($canViewFinance)
                                    <td class="text-end">{{ MoneyService::formatVnd((int) $doc->total_cost) }}</td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
@endsection
