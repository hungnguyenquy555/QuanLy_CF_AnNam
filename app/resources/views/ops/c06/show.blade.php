@extends('layouts.metis')
@section('title', 'Chi tiết đơn mua '.$order->display_code.' · '.$shop['shop_name'])
@section('topbar', 'Chi tiết đơn mua')
@section('content')
@php
    use App\Domains\Operations\Services\C06_Purchase\PurchaseOrderService;
    use App\Domains\Shared\InventoryService;
    use App\Domains\Shared\MoneyService;

    $qty = fn (int $milli): string => InventoryService::format($milli);
@endphp

<x-page-header title="Đơn mua {{ $order->display_code }} · {{ $order->supplier_name }}"
               subtitle="Trạng thái: {{ PurchaseOrderService::STATUS_LABELS[$order->status] ?? $order->status }}">
    <a class="btn btn-outline-secondary" href="{{ route('c06.index') }}">Danh sách đơn mua</a>
    @if($access['approve'] && $order->status === 'draft')
        <form method="post" action="{{ route('c06.orders.approve', $order->id) }}" class="d-inline">
            @csrf
            <button class="btn btn-primary" type="submit">Phê duyệt đơn mua</button>
        </form>
    @endif
</x-page-header>

@include('ops.c06._nav')

<div class="stat-strip">
    <div class="stat">
        <span class="stat-label">Trạng thái</span>
        <span class="stat-value">{{ PurchaseOrderService::STATUS_LABELS[$order->status] ?? $order->status }}</span>
        @if($order->approver_name)
            <span class="stat-note">Duyệt bởi {{ $order->approver_name }}</span>
        @endif
    </div>
    <div class="stat">
        <span class="stat-label">Tiến độ nhận</span>
        <span class="stat-value">{{ $qty($summary['received_milli']) }} / {{ $qty($summary['ordered_milli']) }}</span>
        <span class="stat-note">Còn thiếu {{ $qty($summary['remaining_milli']) }}</span>
    </div>
    @if($canViewFinance)
        <div class="stat">
            <span class="stat-label">Tổng giá trị đơn</span>
            <span class="stat-value">{{ MoneyService::formatVnd($summary['grand_total']) }}</span>
            <span class="stat-note">CK {{ MoneyService::formatVnd($summary['discount_amount']) }} · Ship {{ MoneyService::formatVnd($summary['shipping_cost']) }}</span>
        </div>
        <div class="stat">
            <span class="stat-label">Giá trị đã nhận</span>
            <span class="stat-value">{{ MoneyService::formatVnd($summary['received_value']) }}</span>
        </div>
    @endif
</div>

<div class="card mb-3">
    <div class="card-header"><h2 class="h6 mb-0">Dòng nguyên liệu đặt mua</h2></div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th>Nguyên liệu</th>
                        <th>ĐVT</th>
                        <th class="text-end">Đặt</th>
                        <th class="text-end">Đã nhận</th>
                        <th class="text-end">Còn thiếu</th>
                        @if($canViewFinance)
                            <th class="text-end">Giá trị gốc</th>
                            <th class="text-end">Chiết khấu</th>
                            <th class="text-end">Vận chuyển</th>
                            <th class="text-end">Giá trị nhập</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach($lines as $line)
                        <tr>
                            <td class="fw-semibold">{{ $line->ingredient_name }}</td>
                            <td>{{ $line->unit }}</td>
                            <td class="text-end">{{ $qty((int) $line->quantity_milli) }}</td>
                            <td class="text-end text-success">{{ $qty((int) $line->received_milli) }}</td>
                            <td class="text-end">{{ $qty((int) $line->remaining_milli) }}</td>
                            @if($canViewFinance)
                                <td class="text-end">{{ MoneyService::formatVnd((int) $line->gross_cost) }}</td>
                                <td class="text-end">-{{ MoneyService::formatVnd((int) $line->discount_allocated) }}</td>
                                <td class="text-end">+{{ MoneyService::formatVnd((int) $line->shipping_allocated) }}</td>
                                <td class="text-end fw-semibold">{{ MoneyService::formatVnd((int) $line->total_cost) }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</div>

@if($access['manage'] && in_array($order->status, ['approved', 'partial'], true) && $summary['remaining_milli'] > 0)
    <div class="card mb-3">
        <div class="card-header"><h2 class="h6 mb-0">Lập phiếu nhận hàng & kiểm tra chất lượng</h2></div>
        <div class="card-body">
            @foreach($lines as $line)
                @continue($line->remaining_milli <= 0)
                <form method="post" action="{{ route('c06.receipts.store', $order->id) }}" class="border rounded p-3 mb-2 row g-2">
                    @csrf
                    <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                    <input type="hidden" name="reason" value="Nhận hàng đơn mua {{ $order->display_code }}">
                    <input type="hidden" name="lines[0][purchase_order_line_id]" value="{{ $line->id }}">
                    <div class="col-12 fw-semibold">
                        {{ $line->ingredient_name }} — Còn thiếu {{ $qty((int) $line->remaining_milli) }} {{ $line->unit }}
                    </div>
                    <div class="col-md-2">
                        <label class="form-label w-100 small">Kho nhận
                            <select class="form-select form-select-sm" name="warehouse_id" required>
                                @foreach($warehouses as $w)
                                    <option value="{{ $w->id }}">{{ $w->name }}</option>
                                @endforeach
                            </select>
                        </label>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label w-100 small">SL đạt (nhập kho)
                            <input class="form-control form-control-sm" type="number" step="0.001" min="0.001"
                                   max="{{ InventoryService::milliToDecimal((int) $line->remaining_milli) }}"
                                   name="lines[0][accepted_quantity]" required>
                        </label>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label w-100 small">SL không đạt
                            <input class="form-control form-control-sm" type="number" step="0.001" min="0" value="0"
                                   name="lines[0][rejected_quantity]">
                        </label>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label w-100 small">Mã lô
                            <input class="form-control form-control-sm" name="lines[0][lot_code]" maxlength="80" placeholder="Tự sinh nếu trống">
                        </label>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label w-100 small">Hạn sử dụng
                            <input class="form-control form-control-sm" type="date" name="lines[0][expires_on]" @required((int) ($line->shelf_life_days ?? 0) > 0)>
                        </label>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label w-100 small">Ghi chú kiểm hàng
                            <input class="form-control form-control-sm" name="lines[0][qc_note]" maxlength="255" placeholder="Bắt buộc nếu có hàng lỗi">
                        </label>
                    </div>
                    <div class="col-12 d-flex align-items-center gap-3">
                        <label class="form-check-label small">
                            <input class="form-check-input me-1" type="checkbox" name="post_now" value="1" checked>
                            Ghi sổ nhập kho ngay
                        </label>
                        <button class="btn btn-sm btn-primary" type="submit">Ghi nhận hàng nhận</button>
                    </div>
                </form>
            @endforeach
        </div>
    </div>
@endif

<div class="card">
    <div class="card-header"><h2 class="h6 mb-0">Các phiếu nhận hàng của đơn mua</h2></div>
    <div class="card-body p-0">
        @if($receipts->isEmpty())
            <div class="empty-state">
                <strong>Chưa có dữ liệu</strong>
                <span>Chưa có phiếu nhận hàng nào cho đơn mua này.</span>
            </div>
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Phiếu</th>
                            <th>Kho nhận</th>
                            <th>Trạng thái</th>
                            <th>Chi tiết lô & kiểm hàng</th>
                            @if($canViewFinance)<th class="text-end">Giá trị nhập</th>@endif
                            <th class="text-end">Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($receipts as $doc)
                            <tr>
                                <td class="fw-semibold">#{{ $doc->id }}</td>
                                <td>{{ $doc->warehouse_name }}</td>
                                <td>
                                    <span class="badge bg-secondary-subtle text-secondary-emphasis">
                                        {{ ['draft' => 'Nháp', 'posted' => 'Đã ghi sổ', 'reversed' => 'Đã đảo'][$doc->status] ?? $doc->status }}
                                    </span>
                                </td>
                                <td class="small">
                                    @foreach($doc->lines as $dl)
                                        @php $qcLine = $doc->qc['lines'][(string) $dl->id] ?? null; @endphp
                                        <div>
                                            {{ $dl->ingredient_name }}: đạt {{ $qty((int) $dl->quantity_milli) }} {{ $dl->unit }}
                                            @if($dl->lot_code) · Lô {{ $dl->lot_code }}@endif
                                            @if($dl->expires_on) · HSD {{ \App\Support\VnDate::show($dl->expires_on) }}@endif
                                            @if($qcLine && (int) ($qcLine['rejected_milli'] ?? 0) > 0)
                                                · <span class="text-danger">Không đạt {{ $qty((int) $qcLine['rejected_milli']) }} {{ $dl->unit }} ({{ $qcLine['qc_note'] }})</span>
                                            @endif
                                        </div>
                                    @endforeach
                                </td>
                                @if($canViewFinance)
                                    <td class="text-end">{{ MoneyService::formatVnd((int) $doc->total_cost) }}</td>
                                @endif
                                <td class="text-end">
                                    @if($access['manage'] && $doc->status === 'draft')
                                        <form method="post" action="{{ route('c06.receipts.post', $doc->id) }}">
                                            @csrf
                                            <button class="btn btn-sm btn-primary" type="submit">Ghi sổ nhập kho</button>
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
