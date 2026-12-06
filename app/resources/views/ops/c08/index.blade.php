@extends('layouts.metis')
@section('title', 'Quản lý giao hàng (C08) · '.$shop['shop_name'])
@section('topbar', 'Quản lý giao hàng (C08)')

@php
    $money = fn (int $amount): string => \App\Domains\Shared\MoneyService::formatVnd($amount);
    $statusBadges = [
        'waiting' => 'bg-secondary-subtle text-secondary-emphasis',
        'dispatched' => 'bg-primary-subtle text-primary-emphasis',
        'delivered' => 'bg-success-subtle text-success-emphasis',
        'failed' => 'bg-warning-subtle text-warning-emphasis',
        'returned' => 'bg-danger-subtle text-danger-emphasis',
    ];
@endphp

@section('content')
<x-page-header
    title="Điều phối giao hàng"
    subtitle="{{ $isCoordinator ? 'Tiếp nhận đơn giao hàng, phân công shipper/ĐVVC, theo dõi trạng thái pha chế, thanh toán và đối soát COD.' : 'Danh sách các đơn giao hàng được phân công cho bạn.' }}">
    @if($isCoordinator)
        <a class="btn btn-primary btn-sm" href="{{ route('c08.create') }}"><i class="bi bi-plus-lg me-1"></i>Tạo đơn giao hàng</a>
        <a class="btn btn-outline-secondary btn-sm" href="{{ route('c08.stats') }}"><i class="bi bi-bar-chart me-1"></i>Thống kê</a>
    @endif
    @if($isAdmin)
        <a class="btn btn-outline-secondary btn-sm" href="{{ route('c08.zones') }}"><i class="bi bi-geo-alt me-1"></i>Khu vực & phí</a>
        <a class="btn btn-outline-secondary btn-sm" href="{{ route('c08.integrations') }}"><i class="bi bi-truck me-1"></i>Đơn vị vận chuyển</a>
    @endif
</x-page-header>

<div class="stat-strip mb-4">
    <div class="stat">
        <span class="stat-label">Đơn hiển thị</span>
        <span class="stat-value">{{ $deliveries->count() }}</span>
    </div>
    <div class="stat">
        <span class="stat-label">Chờ lấy / Đang giao</span>
        <span class="stat-value">{{ $deliveries->whereIn('status', ['waiting', 'dispatched'])->count() }}</span>
    </div>
    <div class="stat">
        <span class="stat-label">Đã giao</span>
        <span class="stat-value">{{ $deliveries->where('status', 'delivered')->count() }}</span>
    </div>
    @if($isCoordinator)
        <div class="stat">
            <span class="stat-label">COD chờ đối soát</span>
            <span class="stat-value">{{ $money((int) $deliveries->where('status', 'delivered')->whereNull('reconciled_at')->sum('cod_received')) }}</span>
        </div>
    @endif
</div>

@if($isCoordinator)
    <form class="card card-body mb-4" method="get" action="{{ route('c08.index') }}">
        <div class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small mb-1" for="filter-q">Tìm kiếm</label>
                <input class="form-control form-control-sm" id="filter-q" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Mã đơn, người nhận, SĐT...">
            </div>
            <div class="col-md-3">
                <label class="form-label small mb-1" for="filter-status">Trạng thái giao</label>
                <select class="form-select form-select-sm" id="filter-status" name="status">
                    <option value="">Tất cả trạng thái</option>
                    @foreach($statusLabels as $code => $label)
                        <option value="{{ $code }}" @selected(($filters['status'] ?? '') === $code)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small mb-1" for="filter-zone">Khu vực</label>
                <select class="form-select form-select-sm" id="filter-zone" name="zone_id">
                    <option value="">Tất cả khu vực</option>
                    @foreach($zones as $zone)
                        <option value="{{ $zone->id }}" @selected((string) ($filters['zone_id'] ?? '') === (string) $zone->id)>{{ $zone->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button class="btn btn-sm btn-primary flex-grow-1" type="submit">Lọc</button>
                <a class="btn btn-sm btn-outline-secondary" href="{{ route('c08.index') }}">Xóa lọc</a>
            </div>
        </div>
    </form>

    @if($unattachedOrders->isNotEmpty())
        <div class="card mb-4 border-warning">
            <div class="card-header fw-semibold">Đơn kênh giao hàng đã xác nhận chờ tiếp nhận địa chỉ ({{ $unattachedOrders->count() }})</div>
            <div class="card-body">
                @foreach($unattachedOrders as $order)
                    <form class="row g-2 align-items-end border-bottom pb-3 mb-3" method="post" action="{{ route('c08.orders.attach', $order->id) }}">
                        @csrf
                        <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                        <div class="col-md-2">
                            <div class="fw-semibold">{{ $order->order_code ?? ('#'.$order->id) }}</div>
                            <small class="text-muted">{{ $order->prep_status['label'] }} · {{ $money($order->payment_summary['payable']) }}</small>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small mb-1">Khu vực</label>
                            <select class="form-select form-select-sm" name="delivery_zone_id" required>
                                @foreach($zones->where('active', true) as $z)
                                    <option value="{{ $z->id }}">{{ $z->name }} ({{ $money($z->fee) }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small mb-1">Người nhận</label>
                            <input class="form-control form-control-sm" name="recipient" value="{{ $order->contact_name }}" required>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small mb-1">SĐT</label>
                            <input class="form-control form-control-sm" name="phone" value="{{ $order->contact_phone }}" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small mb-1">Địa chỉ giao</label>
                            <input class="form-control form-control-sm" name="address" required placeholder="Số nhà, đường, phường/xã">
                        </div>
                        <div class="col-md-1">
                            <button class="btn btn-sm btn-warning w-100" type="submit">Nhận</button>
                        </div>
                    </form>
                @endforeach
            </div>
        </div>
    @endif
@endif

@forelse($deliveries as $delivery)
    <div class="card mb-3">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <strong>Giao hàng #{{ $delivery->id }}</strong>
                <span class="text-muted">· Đơn {{ $delivery->order_code ?? ('#'.$delivery->order_id) }}</span>
                <span class="text-muted">· {{ $delivery->zone_name }}</span>
            </div>
            <div class="d-flex flex-wrap gap-1">
                <span class="badge bg-info-subtle text-info-emphasis">Pha chế: {{ $delivery->prep_status['label'] }}</span>
                <span class="badge {{ $statusBadges[$delivery->status] ?? 'bg-secondary-subtle text-secondary-emphasis' }}">Giao: {{ $delivery->status_label }}</span>
                <span class="badge bg-light text-dark border">Tiền: {{ $delivery->payment_summary['status_label'] }}</span>
            </div>
        </div>
        <div class="card-body">
            <div class="row g-3 align-items-center">
                <div class="col-md-5">
                    <div class="fw-semibold">{{ $delivery->recipient }} · {{ $delivery->phone }}</div>
                    <div class="small text-muted">{{ $delivery->address }}</div>
                    <div class="small mt-1">
                        Người giao: <strong>{{ $delivery->courier_name ?: ($delivery->meta['provider_name'] ?? 'Chưa phân công') }}</strong>
                        @if(!empty($delivery->meta['tracking_code']))
                            · Mã vận đơn: <code>{{ $delivery->meta['tracking_code'] }}</code>
                        @endif
                    </div>
                    @if($delivery->failure_reason)
                        <div class="small text-danger mt-1">Lý do: {{ $delivery->failure_reason }}</div>
                    @endif
                </div>
                <div class="col-md-4 small">
                    <div>Phí giao: <strong>{{ $money($delivery->delivery_fee) }}</strong></div>
                    <div>Tổng phải trả: <strong>{{ $money($delivery->payment_summary['payable']) }}</strong> · Còn thu: <strong>{{ $money($delivery->payment_summary['outstanding']) }}</strong></div>
                    @if($delivery->status === 'delivered')
                        <div>COD thực thu: <strong>{{ $money($delivery->cod_received) }}</strong>
                            @if($delivery->reconciled_at)
                                <span class="badge bg-success-subtle text-success-emphasis ms-1">Đã đối soát</span>
                            @elseif($delivery->cod_received > 0)
                                <span class="badge bg-warning-subtle text-warning-emphasis ms-1">Chờ đối soát</span>
                            @endif
                        </div>
                    @endif
                </div>
                <div class="col-md-3 text-md-end">
                    <a class="btn btn-sm btn-outline-primary" href="{{ route('c08.show', $delivery->id) }}">Chi tiết & xử lý</a>
                </div>
            </div>
        </div>
    </div>
@empty
    <div class="card">
        <div class="card-body text-center text-muted py-4">Chưa có dữ liệu đơn giao hàng.</div>
    </div>
@endforelse
@endsection
