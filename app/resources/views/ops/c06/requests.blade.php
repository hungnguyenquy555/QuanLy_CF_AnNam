@extends('layouts.metis')
@section('title', 'Yêu cầu mua hàng & đề xuất nhập · '.$shop['shop_name'])
@section('topbar', 'Yêu cầu mua hàng')
@section('content')
@php
    use App\Domains\Operations\Services\C06_Purchase\PurchaseRequestService;
    use App\Domains\Shared\InventoryService;

    $qty = fn (int $milli): string => InventoryService::format($milli);
@endphp

<x-page-header title="Yêu cầu mua hàng & đề xuất nhập kho" subtitle="Tính toán đề xuất nhập theo tồn khả dụng trừ lượng đang chờ nhận từ đơn mua đã duyệt.">
    <a class="btn btn-outline-secondary" href="{{ route('c06.index') }}">Về danh sách đơn mua</a>
</x-page-header>

@include('ops.c06._nav')

<div class="card mb-3">
    <div class="card-header"><h2 class="h6 mb-0">Đề xuất nhập nguyên liệu sắp hết (C06.02)</h2></div>
    <div class="card-body p-0">
        @if($suggestions->isEmpty())
            <div class="empty-state">
                <strong>Chưa có dữ liệu</strong>
                <span>Không có nguyên liệu nào dưới ngưỡng cần đề xuất nhập thêm.</span>
            </div>
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Nguyên liệu</th>
                            <th>ĐVT</th>
                            <th class="text-end">Khả dụng</th>
                            <th class="text-end">Đang chờ nhận (PO)</th>
                            <th class="text-end">Ngưỡng tối thiểu</th>
                            <th class="text-end">Đề xuất nhập</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($suggestions as $item)
                            <tr>
                                <td class="fw-semibold">{{ $item['name'] }}</td>
                                <td>{{ $item['unit'] }}</td>
                                <td class="text-end text-danger">{{ $qty($item['available_milli']) }}</td>
                                <td class="text-end">{{ $qty($item['pending_po_milli']) }}</td>
                                <td class="text-end">{{ $qty($item['low_stock_milli']) }}</td>
                                <td class="text-end fw-semibold text-primary">{{ $qty($item['suggested_milli']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>

@if($access['manage'])
    <details class="card mb-3">
        <summary class="card-header fw-semibold">
            <i class="bi bi-plus-circle me-1"></i>Tạo yêu cầu mua hàng mới (C06.01)
        </summary>
        <div class="card-body">
            <form method="post" action="{{ route('c06.requests.store') }}" class="row g-3">
                @csrf
                <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <div class="col-md-8">
                    <label class="form-label w-100">Lý do mua hàng
                        <input class="form-control" name="reason" required maxlength="255" placeholder="Ví dụ: Bổ sung cà phê rang xay cho tuần mới">
                    </label>
                </div>
                <div class="col-md-4">
                    <label class="form-label w-100">Ngày cần hàng
                        <input class="form-control" type="date" name="needed_on">
                    </label>
                </div>
                <div class="col-12">
                    @for($i = 0; $i < 3; $i++)
                        <div class="row g-2 mb-2">
                            <div class="col-md-8">
                                <select class="form-select form-select-sm" name="lines[{{ $i }}][ingredient_id]" @required($i === 0)>
                                    <option value="">— Chọn nguyên liệu —</option>
                                    @foreach($ingredients as $ing)
                                        <option value="{{ $ing->id }}">{{ $ing->name }} ({{ $ing->unit }})</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-4">
                                <input class="form-control form-control-sm" type="number" step="0.001" min="0.001" name="lines[{{ $i }}][quantity]" placeholder="Số lượng cần" @required($i === 0)>
                            </div>
                        </div>
                    @endfor
                </div>
                <div class="col-12">
                    <button class="btn btn-primary" type="submit">Gửi yêu cầu mua hàng</button>
                </div>
            </form>
        </div>
    </details>
@endif

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Danh sách yêu cầu mua hàng</h2>
        <form method="get" action="{{ route('c06.requests.index') }}" class="d-flex gap-2">
            <select class="form-select form-select-sm" name="status">
                <option value="">Tất cả trạng thái</option>
                @foreach(PurchaseRequestService::STATUS_LABELS as $key => $label)
                    <option value="{{ $key }}" @selected($statusFilter === $key)>{{ $label }}</option>
                @endforeach
            </select>
            <button class="btn btn-sm btn-outline-primary" type="submit">Lọc</button>
        </form>
    </div>
    <div class="card-body p-0">
        @if($requests->isEmpty())
            <div class="empty-state">
                <strong>Chưa có dữ liệu</strong>
                <span>Chưa có yêu cầu mua hàng nào.</span>
            </div>
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Mã yêu cầu</th>
                            <th>Người tạo</th>
                            <th>Nội dung & nguyên liệu</th>
                            <th>Trạng thái</th>
                            <th class="text-end">Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($requests as $pr)
                            <tr>
                                <td class="fw-semibold">{{ $pr->display_code }}</td>
                                <td>{{ $pr->requester_name }}</td>
                                <td>
                                    <div>{{ $pr->display_reason }}</div>
                                    <div class="small text-muted">
                                        @foreach($pr->hydrated_items as $item)
                                            <span class="me-2">{{ $item['ingredient_name'] }}: {{ $qty($item['quantity_milli']) }} {{ $item['unit'] }}</span>
                                        @endforeach
                                    </div>
                                </td>
                                <td>
                                    <span class="badge bg-secondary-subtle text-secondary-emphasis">{{ PurchaseRequestService::STATUS_LABELS[$pr->status] ?? $pr->status }}</span>
                                    @if($pr->reject_reason)
                                        <div class="small text-danger mt-1">Lý do: {{ $pr->reject_reason }}</div>
                                    @endif
                                </td>
                                <td class="text-end">
                                    @if($access['approve'] && $pr->status === 'pending')
                                        <form method="post" action="{{ route('c06.requests.approve', $pr->id) }}" class="d-inline">
                                            @csrf
                                            <button class="btn btn-sm btn-success" type="submit">Duyệt</button>
                                        </form>
                                        <form method="post" action="{{ route('c06.requests.reject', $pr->id) }}" class="d-inline-flex gap-1 ms-1">
                                            @csrf
                                            <input class="form-control form-control-sm" style="width: 10rem" name="reason" required placeholder="Lý do từ chối">
                                            <button class="btn btn-sm btn-outline-danger" type="submit">Từ chối</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
@endsection
