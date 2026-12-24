@extends('layouts.metis')
@section('title', 'Thống kê kho · '.$shop['shop_name'])
@section('topbar', 'Quản lý kho')
@section('content')
@php
    use App\Domains\Operations\Services\C04_Inventory\StockQueryService;
    use App\Domains\Shared\InventoryService;
    use App\Domains\Shared\MoneyService;

    $qty = fn (int $milli): string => ($milli < 0 ? '-' : '').InventoryService::format(abs($milli));
    $reservationStatus = ['reserved' => 'Đang giữ', 'consumed' => 'Đã trừ khi pha', 'released' => 'Đã giải phóng'];
@endphp

<x-page-header title="Thống kê kho & sản xuất" subtitle="Giữ chỗ / trừ kho theo công thức, hao hụt pha lại và hủy sau pha, tiêu hao, giá trị tồn và sản xuất bán thành phẩm." />

@include('ops.c04._nav')

<div class="card mb-3">
    <div class="card-header d-flex flex-wrap gap-2 justify-content-between align-items-center">
        <h2 class="h6 mb-0">Thống kê tiêu hao nguyên liệu ({{ \Illuminate\Support\Carbon::parse($consumption['from'])->format('d/m/Y') }} – {{ \Illuminate\Support\Carbon::parse($consumption['to'])->format('d/m/Y') }})</h2>
        <form method="get" action="{{ route('c04.reports') }}" class="d-flex gap-2">
            <input class="form-control form-control-sm" type="date" name="from" value="{{ $consumption['from'] }}" aria-label="Từ ngày">
            <input class="form-control form-control-sm" type="date" name="to" value="{{ $consumption['to'] }}" aria-label="Đến ngày">
            <button class="btn btn-sm btn-outline-primary">Xem</button>
        </form>
    </div>
    <div class="card-body p-0">
        @if($consumption['rows']->isEmpty())
            <div class="empty-state"><strong>Chưa có dữ liệu</strong><span>Chưa có tiêu hao trong khoảng thời gian này.</span></div>
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Nguyên liệu</th>
                            @foreach(StockQueryService::CONSUMPTION_BUCKETS as $label)
                                <th class="text-end">{{ $label }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($consumption['rows'] as $row)
                            <tr>
                                <td>{{ $row['name'] }} <small class="text-muted">{{ $row['unit'] }}</small></td>
                                @foreach(array_keys(StockQueryService::CONSUMPTION_BUCKETS) as $bucket)
                                    <td class="text-end">
                                        {{ $qty($row[$bucket]['quantity_milli']) }}
                                        @if($canCost)<br><small class="text-muted">{{ MoneyService::formatVnd($row[$bucket]['cost']) }}</small>@endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                    @if($canCost)
                        <tfoot>
                            <tr>
                                <th>Tổng giá trị</th>
                                @foreach(array_keys(StockQueryService::CONSUMPTION_BUCKETS) as $bucket)
                                    <th class="text-end">{{ MoneyService::formatVnd((int) ($consumption['totals'][$bucket]['cost'] ?? 0)) }}</th>
                                @endforeach
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
            <p class="small text-muted px-3 py-2 mb-0">Món hủy sau khi đã pha được chuyển từ "Bán hàng" sang "Hao hụt" theo chính sách, không trừ kho lần hai.</p>
        @endif
    </div>
</div>

@if($valuation !== null)
    <div class="card mb-3">
        <div class="card-header d-flex justify-content-between">
            <h2 class="h6 mb-0">Giá trị tồn kho · {{ $valuation['method'] }}</h2>
            <strong>{{ MoneyService::formatVnd($valuation['total']) }}</strong>
        </div>
        <div class="card-body p-0">
            @if($valuation['rows']->isEmpty())
                <div class="empty-state"><strong>Chưa có dữ liệu</strong><span>Chưa có nguyên liệu.</span></div>
            @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th>Nguyên liệu</th><th class="text-end">Tồn</th><th class="text-end">Giá vốn BQ</th><th class="text-end">Giá trị</th><th class="text-end">Tổng sổ movement</th><th>Đối chiếu</th></tr></thead>
                        <tbody>
                            @foreach($valuation['rows'] as $row)
                                <tr>
                                    <td>{{ $row->name }}</td>
                                    <td class="text-end">{{ $qty((int) $row->stock_milli) }} {{ $row->unit }}</td>
                                    {{-- avg_cost is DECIMAL(14,4): the cost of one stock unit (1 g, 1 ml), so it has decimals. Rounded here for display only; "Giá trị" is computed from the exact number. --}}
                                    <td class="text-end">{{ MoneyService::formatVnd((int) round((float) $row->avg_cost)) }}</td>
                                    <td class="text-end">{{ MoneyService::formatVnd((int) $row->value) }}</td>
                                    <td class="text-end">{{ $qty((int) $row->ledger_milli) }}</td>
                                    <td>{!! $row->ledger_matches ? '<span class="badge text-bg-success">Khớp</span>' : '<span class="badge text-bg-warning">Lệch sổ (tồn chưa qua movement)</span>' !!}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
@endif

<div class="row g-3 mb-3">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Nguyên liệu đang giữ cho món đã xác nhận</h2></div>
            <div class="card-body p-0">
                @forelse($kitchen['reserved'] as $row)
                    <div class="d-flex justify-content-between px-3 py-2 border-bottom">
                        <span>{{ $row->ingredient_name }} <small class="text-muted">· {{ $row->name_snapshot ?? 'Món #'.$row->order_item_id }}</small></span>
                        <span>{{ $qty((int) $row->quantity_milli) }} {{ $row->unit }}</span>
                    </div>
                @empty
                    <div class="empty-state"><strong>Chưa có dữ liệu</strong><span>Không có nguyên liệu đang giữ chỗ.</span></div>
                @endforelse
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Giữ chỗ đã trừ kho / đã giải phóng</h2></div>
            <div class="card-body p-0">
                @forelse($kitchen['recent'] as $row)
                    <div class="d-flex justify-content-between px-3 py-2 border-bottom">
                        <span>{{ $row->ingredient_name }} <small class="text-muted">· {{ $row->name_snapshot ?? 'Món #'.$row->order_item_id }}</small></span>
                        <span>{{ $qty((int) $row->quantity_milli) }} {{ $row->unit }} · {{ $reservationStatus[$row->status] ?? $row->status }}</span>
                    </div>
                @empty
                    <div class="empty-state"><strong>Chưa có dữ liệu</strong><span>Chưa có giữ chỗ nào được xử lý.</span></div>
                @endforelse
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Hao hụt do pha chế lại</h2></div>
            <div class="card-body p-0">
                @forelse($kitchen['remakes'] as $row)
                    <div class="d-flex justify-content-between px-3 py-2 border-bottom">
                        <span>{{ $row->ingredient_name }} <small class="text-muted">· {{ $row->name_snapshot ?? $row->reason }}</small></span>
                        <span>{{ $qty(abs((int) $row->change_milli)) }} {{ $row->unit }}@if($canCost) · {{ MoneyService::formatVnd((int) $row->value) }}@endif</span>
                    </div>
                @empty
                    <div class="empty-state"><strong>Chưa có dữ liệu</strong><span>Chưa có món pha lại.</span></div>
                @endforelse
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Hao hụt do khách hủy món đã pha</h2></div>
            <div class="card-body p-0">
                @forelse($kitchen['cancelled'] as $row)
                    <div class="d-flex justify-content-between px-3 py-2 border-bottom">
                        <span>{{ $row->ingredient_name ?? '—' }} <small class="text-muted">· {{ $row->name_snapshot ?? '' }} · {{ $row->reason }}</small></span>
                        <span>{{ $qty((int) $row->quantity_milli) }} {{ $row->unit }}@if($canCost) · {{ MoneyService::formatVnd((int) $row->cost_amount) }}@endif</span>
                    </div>
                @empty
                    <div class="empty-state"><strong>Chưa có dữ liệu</strong><span>Chưa có món bị hủy sau khi pha.</span></div>
                @endforelse
            </div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header"><h2 class="h6 mb-0">Sản xuất bán thành phẩm</h2></div>
    <div class="card-body">
        @if($producible->isEmpty())
            <div class="empty-state"><strong>Chưa có dữ liệu</strong><span>Chưa có bán thành phẩm nào có công thức sản xuất (khai báo tại màn Nguyên vật liệu).</span></div>
        @elseif($canManage)
            <form method="post" action="{{ route('c04.production.store') }}" class="row g-2 align-items-end">
                @csrf
                <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <div class="col-md-4">
                    <label class="form-label" for="c04-prod-ing">Bán thành phẩm *</label>
                    <select class="form-select" id="c04-prod-ing" name="ingredient_id">
                        @foreach($producible as $item)
                            <option value="{{ $item->id }}">{{ $item->name }} ({{ $item->unit }}) · mẻ chuẩn {{ $qty((int) $item->recipe['yield_milli']) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="c04-prod-wh">Kho *</label>
                    <select class="form-select" id="c04-prod-wh" name="warehouse_id">
                        @foreach($warehouses as $warehouse)
                            <option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="c04-prod-qty">Sản lượng *</label>
                    <input class="form-control" id="c04-prod-qty" name="quantity" required inputmode="decimal">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="c04-prod-note">Ghi chú</label>
                    <input class="form-control" id="c04-prod-note" name="note" maxlength="100">
                </div>
                <div class="col-12"><button class="btn btn-primary">Ghi nhận sản xuất</button></div>
            </form>
        @else
            <p class="mb-0 text-muted">{{ $producible->count() }} bán thành phẩm có công thức. Chỉ thủ kho / quản lý được ghi nhận sản xuất.</p>
        @endif
    </div>
</div>
@endsection
