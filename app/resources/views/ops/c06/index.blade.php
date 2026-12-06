@extends('layouts.metis')
@section('title', 'Mua hàng & nhập hàng · '.$shop['shop_name'])
@section('topbar', 'Mua hàng & nhập hàng')
@section('content')
@php
    use App\Domains\Operations\Services\C06_Purchase\PurchaseOrderService;
    use App\Domains\Shared\InventoryService;
    use App\Domains\Shared\MoneyService;

    $qty = fn (int $milli): string => InventoryService::format($milli);
@endphp

<x-page-header title="Quản lý mua hàng và nhập hàng" subtitle="Tạo đơn đặt hàng NCC, phê duyệt, nhập hàng từng phần theo lô & hạn dùng, đối chiếu công nợ.">
    <a class="btn btn-outline-secondary" href="{{ route('c06.export', $filters) }}">
        <i class="bi bi-download me-1"></i>Xuất CSV
    </a>
</x-page-header>

@include('ops.c06._nav')

<div class="stat-strip">
    <div class="stat">
        <span class="stat-label">Đơn mua trong lọc</span>
        <span class="stat-value">{{ $totals['orders_count'] }}</span>
    </div>
    <div class="stat {{ $suggestionsCount > 0 ? 'is-alert' : '' }}">
        <span class="stat-label">Nguyên liệu cần đề xuất nhập</span>
        <span class="stat-value">{{ $suggestionsCount }}</span>
        <span class="stat-note"><a href="{{ route('c06.requests.index') }}">Xem đề xuất</a></span>
    </div>
    @if($canViewFinance)
        <div class="stat">
            <span class="stat-label">Tổng giá trị đặt</span>
            <span class="stat-value">{{ MoneyService::formatVnd($totals['grand_total'] ?? 0) }}</span>
        </div>
        <div class="stat">
            <span class="stat-label">Giá trị đã nhận</span>
            <span class="stat-value">{{ MoneyService::formatVnd($totals['received_value'] ?? 0) }}</span>
        </div>
    @endif
</div>

@if($access['manage'])
    <details class="card mb-3">
        <summary class="card-header fw-semibold">
            <i class="bi bi-plus-circle me-1"></i>Tạo đơn đặt hàng nhà cung cấp (PO nháp)
        </summary>
        <div class="card-body">
            <form method="post" action="{{ route('c06.orders.store') }}" class="row g-3">
                @csrf
                <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <div class="col-md-4">
                    <label class="form-label w-100">Nhà cung cấp
                        <select class="form-select" name="supplier_id" required>
                            @forelse($activeSuppliers as $supplier)
                                <option value="{{ $supplier->id }}">{{ $supplier->code }} · {{ $supplier->name }}</option>
                            @empty
                                <option value="">Chưa có dữ liệu</option>
                            @endforelse
                        </select>
                    </label>
                </div>
                <div class="col-md-4">
                    <label class="form-label w-100">Từ yêu cầu mua đã duyệt (tùy chọn)
                        <select class="form-select" name="purchase_request_id">
                            <option value="">— Không liên kết —</option>
                            @foreach($approvedRequests as $pr)
                                <option value="{{ $pr->id }}">{{ $pr->display_code }} · {{ $pr->display_reason }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
                <div class="col-md-2">
                    <label class="form-label w-100">Ngày dự kiến giao
                        <input class="form-control" type="date" name="expected_on">
                    </label>
                </div>
                <div class="col-md-2">
                    <label class="form-label w-100">Hạn thanh toán
                        <input class="form-control" type="date" name="due_on">
                    </label>
                </div>

                <div class="col-12">
                    <div class="border rounded p-3">
                        <div class="fw-semibold mb-2">Dòng nguyên liệu đặt mua</div>
                        @for($i = 0; $i < 3; $i++)
                            <div class="row g-2 mb-2">
                                <div class="col-md-5">
                                    <select class="form-select form-select-sm" name="lines[{{ $i }}][ingredient_id]" @required($i === 0)>
                                        <option value="">— Chọn nguyên liệu —</option>
                                        @foreach($ingredients as $ing)
                                            <option value="{{ $ing->id }}">{{ $ing->name }} ({{ $ing->unit }})</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <input class="form-control form-control-sm" type="number" step="0.001" min="0.001" name="lines[{{ $i }}][quantity]" placeholder="Số lượng" @required($i === 0)>
                                </div>
                                <div class="col-md-4">
                                    <input class="form-control form-control-sm" type="number" min="0" step="1" name="lines[{{ $i }}][total_cost]" placeholder="Thành tiền (VND)" @required($i === 0)>
                                </div>
                            </div>
                        @endfor
                    </div>
                </div>

                <div class="col-md-3">
                    <label class="form-label w-100">Chiết khấu mua hàng (VND)
                        <input class="form-control" type="number" min="0" step="1" name="discount_amount" value="0">
                    </label>
                </div>
                <div class="col-md-3">
                    <label class="form-label w-100">Chi phí vận chuyển (VND)
                        <input class="form-control" type="number" min="0" step="1" name="shipping_cost" value="0">
                    </label>
                </div>
                <div class="col-md-3">
                    <label class="form-label w-100">Xử lý phí vận chuyển
                        <select class="form-select" name="shipping_allocation">
                            <option value="allocate">Phân bổ vào giá trị nhập kho</option>
                            <option value="separate">Ghi chi phí vận chuyển riêng</option>
                        </select>
                    </label>
                </div>
                <div class="col-md-3">
                    <label class="form-label w-100">Ghi chú
                        <input class="form-control" name="note" maxlength="2000" placeholder="Điều khoản giao nhận...">
                    </label>
                </div>
                <div class="col-12">
                    <button class="btn btn-primary" type="submit">Lưu đơn mua nháp</button>
                    <small class="text-muted ms-2">Đơn mua nháp và đơn đã duyệt không làm tăng tồn kho.</small>
                </div>
            </form>
        </div>
    </details>
@endif

<div class="card">
    <div class="card-header d-flex flex-wrap gap-2 align-items-center justify-content-between">
        <h2 class="h6 mb-0">Lịch sử đơn mua hàng</h2>
        <form method="get" action="{{ route('c06.index') }}" class="d-flex flex-wrap gap-2">
            <input class="form-control form-control-sm" style="width: 11rem" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Tìm mã PO / NCC">
            <select class="form-select form-select-sm" style="width: 11rem" name="supplier_id">
                <option value="">Tất cả NCC</option>
                @foreach($suppliers as $supplier)
                    <option value="{{ $supplier->id }}" @selected(($filters['supplier_id'] ?? '') == $supplier->id)>{{ $supplier->name }}</option>
                @endforeach
            </select>
            <select class="form-select form-select-sm" style="width: 10rem" name="status">
                <option value="">Tất cả trạng thái</option>
                @foreach(['draft' => 'Nháp', 'approved' => 'Đã duyệt', 'partial' => 'Nhận một phần', 'completed' => 'Hoàn tất nhận hàng', 'cancelled' => 'Đã hủy'] as $st => $label)
                    <option value="{{ $st }}" @selected(($filters['status'] ?? '') === $st)>{{ $label }}</option>
                @endforeach
            </select>
            <input class="form-control form-control-sm" style="width: 9rem" type="date" name="from" value="{{ $filters['from'] ?? '' }}">
            <input class="form-control form-control-sm" style="width: 9rem" type="date" name="to" value="{{ $filters['to'] ?? '' }}">
            <button class="btn btn-sm btn-outline-primary" type="submit">Lọc</button>
        </form>
    </div>
    <div class="card-body p-0">
        @if($orders->isEmpty())
            <div class="empty-state">
                <i class="bi bi-bag"></i>
                <strong>Chưa có dữ liệu</strong>
                <span>Chưa có đơn mua hàng nào phù hợp bộ lọc.</span>
            </div>
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Mã đơn</th>
                            <th>Nhà cung cấp</th>
                            <th>Ngày tạo</th>
                            <th>Trạng thái</th>
                            <th class="text-end">Đặt / Nhận</th>
                            @if($canViewFinance)
                                <th class="text-end">Tổng đặt</th>
                                <th class="text-end">Đã nhận</th>
                            @endif
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($orders as $order)
                            <tr>
                                <td class="fw-semibold">{{ $order['code'] }}</td>
                                <td>{{ $order['supplier_name'] }}</td>
                                <td>{{ \Illuminate\Support\Carbon::parse($order['created_at'])->format('d/m/Y H:i') }}</td>
                                <td>
                                    <span class="badge bg-secondary-subtle text-secondary-emphasis">{{ $order['status_label'] }}</span>
                                </td>
                                <td class="text-end">{{ $qty($order['ordered_milli']) }} / {{ $qty($order['received_milli']) }}</td>
                                @if($canViewFinance)
                                    <td class="text-end">{{ MoneyService::formatVnd((int) ($order['grand_total'] ?? 0)) }}</td>
                                    <td class="text-end">{{ MoneyService::formatVnd((int) ($order['received_value'] ?? 0)) }}</td>
                                @endif
                                <td class="text-end">
                                    <a class="btn btn-sm btn-outline-primary" href="{{ route('c06.orders.show', $order['id']) }}">Chi tiết</a>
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
