@extends('layouts.metis')
@section('title', 'Phiếu kho · '.$shop['shop_name'])
@section('topbar', 'Quản lý kho')
@section('content')
@php
    use App\Domains\Operations\Services\C04_Inventory\StockDocumentService;

    $statusLabels = ['draft' => 'Nháp', 'posted' => 'Đã ghi sổ', 'reversed' => 'Đã đảo', 'cancelled' => 'Đã hủy'];
    $kind = array_key_exists($presetKind, StockDocumentService::KINDS) ? $presetKind : 'receipt';
@endphp

<x-page-header title="Phiếu kho" subtitle="Nhập, xuất, chuyển kho, hàng hỏng, thất thoát và sử dụng nội bộ. Phiếu đã ghi sổ không sửa/xóa, chỉ đảo bằng bút toán ngược." />

@include('ops.c04._nav')

@if($canManage)
    <div class="card mb-3">
        <div class="card-header"><h2 class="h6 mb-0">Lập phiếu kho</h2></div>
        <div class="card-body">
            <form method="post" action="{{ route('c04.documents.store') }}" class="row g-2">
                @csrf
                <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <div class="col-md-3">
                    <label class="form-label" for="c04-doc-kind">Loại phiếu *</label>
                    <select class="form-select" id="c04-doc-kind" name="kind" required>
                        @foreach(StockDocumentService::KINDS as $code => $label)
                            <option value="{{ $code }}" @selected($kind === $code)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="c04-doc-wh">Kho *</label>
                    <select class="form-select" id="c04-doc-wh" name="warehouse_id" required>
                        @foreach($warehouses as $warehouse)
                            <option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="c04-doc-target">Kho nhận (chuyển kho)</label>
                    <select class="form-select" id="c04-doc-target" name="target_warehouse_id">
                        <option value="">—</option>
                        @foreach($warehouses as $warehouse)
                            <option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="c04-doc-supplier">Nhà cung cấp (phiếu nhập)</label>
                    <select class="form-select" id="c04-doc-supplier" name="supplier_id">
                        <option value="">—</option>
                        @foreach($suppliers as $supplier)
                            <option value="{{ $supplier->id }}">{{ $supplier->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-5">
                    <label class="form-label" for="c04-doc-reason">Lý do *</label>
                    <input class="form-control" id="c04-doc-reason" name="reason" maxlength="150" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="c04-doc-purpose">Mục đích (sử dụng nội bộ)</label>
                    <input class="form-control" id="c04-doc-purpose" name="purpose" maxlength="60" placeholder="VD: Thử món mới">
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="c04-doc-ref">Số chứng từ</label>
                    <input class="form-control" id="c04-doc-ref" name="reference" maxlength="40">
                </div>
                <div class="col-md-2 form-check mt-4 ps-4">
                    <input class="form-check-input" type="checkbox" value="1" id="c04-doc-post" name="post_now">
                    <label class="form-check-label" for="c04-doc-post">Ghi sổ ngay</label>
                </div>
                <div class="col-12">
                    <table class="table table-sm mb-0">
                        <thead><tr><th>Nguyên liệu</th><th>Số lượng (ĐVT gốc)</th><th>Thành tiền nhập (VND)</th><th>Mã lô nhập</th><th>Hạn dùng</th></tr></thead>
                        <tbody>
                            @for($i = 0; $i < 5; $i++)
                                <tr>
                                    <td>
                                        <select class="form-select form-select-sm" name="lines[{{ $i }}][ingredient_id]" aria-label="Nguyên liệu dòng {{ $i + 1 }}">
                                            <option value="">—</option>
                                            @foreach($ingredients as $ingredient)
                                                <option value="{{ $ingredient->id }}">{{ $ingredient->name }} ({{ $ingredient->unit }})</option>
                                            @endforeach
                                        </select>
                                    </td>
                                    <td><input class="form-control form-control-sm" name="lines[{{ $i }}][quantity]" inputmode="decimal" aria-label="Số lượng dòng {{ $i + 1 }}"></td>
                                    <td><input class="form-control form-control-sm" name="lines[{{ $i }}][total_cost]" inputmode="numeric" aria-label="Thành tiền dòng {{ $i + 1 }}"></td>
                                    <td><input class="form-control form-control-sm" name="lines[{{ $i }}][lot_code]" maxlength="80" aria-label="Mã lô dòng {{ $i + 1 }}"></td>
                                    <td><input class="form-control form-control-sm" type="date" name="lines[{{ $i }}][expires_on]" aria-label="Hạn dùng dòng {{ $i + 1 }}"></td>
                                </tr>
                            @endfor
                        </tbody>
                    </table>
                </div>
                <div class="col-12"><button class="btn btn-primary">Lưu phiếu</button></div>
            </form>
        </div>
    </div>
@endif

<div class="card">
    <div class="card-header">
        <form method="get" action="{{ route('c04.documents.index') }}" class="d-flex flex-wrap gap-2">
            <select class="form-select form-select-sm w-auto" name="kind">
                <option value="">Mọi loại phiếu</option>
                @foreach(StockDocumentService::KINDS + StockDocumentService::OTHER_KIND_LABELS as $code => $label)
                    <option value="{{ $code }}" @selected(($filters['kind'] ?? '') === $code)>{{ $label }}</option>
                @endforeach
            </select>
            <select class="form-select form-select-sm w-auto" name="status">
                <option value="">Mọi trạng thái</option>
                @foreach($statusLabels as $code => $label)
                    <option value="{{ $code }}" @selected(($filters['status'] ?? '') === $code)>{{ $label }}</option>
                @endforeach
            </select>
            <button class="btn btn-sm btn-outline-primary">Lọc</button>
        </form>
    </div>
    <div class="card-body p-0">
        @if($documents->isEmpty())
            <div class="empty-state"><strong>Chưa có dữ liệu</strong><span>Chưa có phiếu kho nào.</span></div>
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>#</th><th>Loại</th><th>Kho</th><th>Lý do</th><th>Người lập</th><th>Trạng thái</th><th>Ngày lập</th></tr></thead>
                    <tbody>
                        @foreach($documents as $document)
                            <tr>
                                <td><a href="{{ route('c04.documents.show', $document->id) }}">#{{ $document->id }}</a></td>
                                <td>{{ StockDocumentService::label($document->kind) }}</td>
                                <td>{{ $document->warehouse_name }}@if($document->target_warehouse_name) → {{ $document->target_warehouse_name }}@endif</td>
                                <td>{{ $document->reason }}</td>
                                <td>{{ $document->user_name }}</td>
                                <td>{{ $statusLabels[$document->status] ?? $document->status }}</td>
                                <td>{{ \Illuminate\Support\Carbon::parse($document->created_at)->format('d/m/Y H:i') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
@endsection
