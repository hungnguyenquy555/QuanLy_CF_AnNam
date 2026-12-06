@extends('layouts.metis')
@section('title', 'Quản lý kho · '.$shop['shop_name'])
@section('topbar', 'Quản lý kho')
@section('content')
@php
    use App\Domains\Shared\InventoryService;
    use App\Domains\Shared\MoneyService;

    $qty = fn (int $milli): string => InventoryService::format($milli);
@endphp

<x-page-header title="Quản lý kho" subtitle="Tồn vật lý, đang giữ cho món đã xác nhận, khả dụng = tồn - giữ chỗ; cảnh báo tồn thấp, vượt mức và hạn sử dụng.">
    <a class="btn btn-outline-secondary" href="{{ route('c04.export', 'balances') }}"><i class="bi bi-download me-1"></i>Xuất tồn kho</a>
    <a class="btn btn-outline-secondary" href="{{ route('c04.export', 'lots') }}"><i class="bi bi-download me-1"></i>Xuất lô</a>
</x-page-header>

@include('ops.c04._nav')

<div class="stat-strip">
    <div class="stat">
        <span class="stat-label">Nguyên liệu đang dùng</span>
        <span class="stat-value">{{ $balances['totals']['ingredients'] }}</span>
    </div>
    <div class="stat {{ $alerts['low']->isNotEmpty() ? 'is-alert' : '' }}">
        <span class="stat-label">Sắp hết</span>
        <span class="stat-value">{{ $alerts['low']->count() }}</span>
    </div>
    <div class="stat">
        <span class="stat-label">Vượt mức tối đa</span>
        <span class="stat-value">{{ $alerts['over']->count() }}</span>
    </div>
    <div class="stat {{ $alerts['expired']->isNotEmpty() ? 'is-alert' : '' }}">
        <span class="stat-label">Lô hết hạn / sắp hết hạn</span>
        <span class="stat-value">{{ $alerts['expired']->count() }} / {{ $alerts['expiring']->count() }}</span>
        <span class="stat-note">cảnh báo trước {{ $alerts['expiry_days'] }} ngày</span>
    </div>
    @if($canCost)
        <div class="stat">
            <span class="stat-label">Giá trị tồn kho</span>
            <span class="stat-value">{{ MoneyService::formatVnd($balances['totals']['value']) }}</span>
        </div>
    @endif
</div>

<div class="card mb-3">
    <div class="card-header d-flex flex-wrap gap-2 align-items-center justify-content-between">
        <h2 class="h6 mb-0">Số lượng tồn kho</h2>
        <form method="get" action="{{ route('c04.index') }}" class="d-flex gap-2">
            <input class="form-control form-control-sm" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Tìm mã / tên">
            <select class="form-select form-select-sm" name="warehouse_id">
                <option value="">Tất cả kho</option>
                @foreach($warehouses as $warehouse)
                    <option value="{{ $warehouse->id }}" @selected(($filters['warehouse_id'] ?? '') == $warehouse->id)>{{ $warehouse->name }}</option>
                @endforeach
            </select>
            <button class="btn btn-sm btn-outline-primary">Lọc</button>
        </form>
    </div>
    <div class="card-body p-0">
        @if($balances['rows']->isEmpty())
            <div class="empty-state">
                <i class="bi bi-box-seam"></i>
                <strong>Chưa có dữ liệu</strong>
                <span>Chưa có nguyên liệu đang sử dụng.</span>
            </div>
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Mã</th><th>Nguyên liệu</th><th>ĐVT</th>
                            <th class="text-end">Tồn vật lý</th><th class="text-end">Đang giữ</th><th class="text-end">Khả dụng</th>
                            <th class="text-end">Hết hạn (khóa)</th>
                            @if($canCost)<th class="text-end">Giá vốn BQ</th><th class="text-end">Giá trị</th>@endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($balances['rows'] as $row)
                            <tr>
                                <td>{{ $row->code }}</td>
                                <td>{{ $row->name }}</td>
                                <td>{{ $row->unit }}</td>
                                <td class="text-end">{{ $qty((int) $row->on_hand_milli) }}</td>
                                <td class="text-end">{{ $row->reserved_view_milli === null ? '—' : $qty((int) $row->reserved_view_milli) }}</td>
                                <td class="text-end {{ $row->available_milli <= 0 ? 'text-danger fw-semibold' : '' }}">{{ $qty((int) $row->available_milli) }}</td>
                                <td class="text-end">{{ $row->expired_milli > 0 ? $qty((int) $row->expired_milli) : '—' }}</td>
                                @if($canCost)
                                    <td class="text-end">{{ MoneyService::formatVnd((int) round((float) $row->avg_cost)) }}</td>
                                    <td class="text-end">{{ MoneyService::formatVnd((int) $row->value) }}</td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Cảnh báo sắp hết nguyên liệu</h2></div>
            <div class="card-body p-0">
                @forelse($alerts['low'] as $alert)
                    <div class="d-flex justify-content-between px-3 py-2 border-bottom">
                        <span>{{ $alert['name'] }} <small class="text-muted">· {{ $alert['scope'] }}</small></span>
                        <span class="text-danger">{{ $qty($alert['quantity_milli']) }} / ngưỡng {{ $qty($alert['threshold_milli']) }} {{ $alert['unit'] }}</span>
                    </div>
                @empty
                    <div class="empty-state"><strong>Chưa có dữ liệu</strong><span>Không có nguyên liệu dưới ngưỡng tối thiểu.</span></div>
                @endforelse
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Cảnh báo tồn kho vượt mức</h2></div>
            <div class="card-body p-0">
                @forelse($alerts['over'] as $alert)
                    <div class="d-flex justify-content-between px-3 py-2 border-bottom">
                        <span>{{ $alert['name'] }} <small class="text-muted">· {{ $alert['scope'] }}</small></span>
                        <span class="text-warning">{{ $qty($alert['quantity_milli']) }} / tối đa {{ $qty($alert['threshold_milli']) }} {{ $alert['unit'] }}</span>
                    </div>
                @empty
                    <div class="empty-state"><strong>Chưa có dữ liệu</strong><span>Không có nguyên liệu vượt tồn tối đa.</span></div>
                @endforelse
            </div>
        </div>
    </div>
    <div class="col-12">
        <div class="card">
            <div class="card-header d-flex flex-wrap gap-2 justify-content-between align-items-center">
                <h2 class="h6 mb-0">Lô hết hạn và sắp hết hạn</h2>
                @if($canApprove)
                    <form method="post" action="{{ route('c04.settings.expiry') }}" class="d-flex gap-2 align-items-center">
                        @csrf
                        <label class="small text-muted" for="c04-expiry-days">Cảnh báo trước (ngày)</label>
                        <input class="form-control form-control-sm" style="width: 6rem" type="number" min="1" max="365" id="c04-expiry-days" name="days" value="{{ $alerts['expiry_days'] }}">
                        <button class="btn btn-sm btn-outline-primary">Lưu</button>
                    </form>
                @endif
            </div>
            <div class="card-body p-0">
                @if($alerts['expired']->isEmpty() && $alerts['expiring']->isEmpty())
                    <div class="empty-state"><strong>Chưa có dữ liệu</strong><span>Không có lô hết hạn hoặc sắp hết hạn.</span></div>
                @else
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead><tr><th>Trạng thái</th><th>Lô</th><th>Nguyên liệu</th><th>Kho</th><th>Hạn dùng</th><th class="text-end">Còn</th>@if($canCost)<th class="text-end">Giá trị</th>@endif<th></th></tr></thead>
                            <tbody>
                                @foreach($alerts['expired']->concat($alerts['expiring']) as $lot)
                                    @php $isExpired = $lot->expires_on < now()->toDateString(); @endphp
                                    <tr>
                                        <td>
                                            @if($isExpired)
                                                <span class="badge text-bg-danger">Đã hết hạn · khóa sử dụng</span>
                                            @else
                                                <span class="badge text-bg-warning">Sắp hết hạn</span>
                                            @endif
                                        </td>
                                        <td>{{ $lot->code }}</td>
                                        <td>{{ $lot->ingredient_name }}</td>
                                        <td>{{ $lot->warehouse_name }}</td>
                                        <td>{{ \Illuminate\Support\Carbon::parse($lot->expires_on)->format('d/m/Y') }}</td>
                                        <td class="text-end">{{ $qty((int) $lot->quantity_milli) }} {{ $lot->unit }}</td>
                                        @if($canCost)<td class="text-end">{{ MoneyService::formatVnd((int) $lot->value) }}</td>@endif
                                        <td class="text-end">
                                            @if($canManage && $isExpired)
                                                <form method="post" action="{{ route('c04.lots.dispose', $lot->id) }}" class="d-flex gap-1 justify-content-end">
                                                    @csrf
                                                    <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                                                    <input class="form-control form-control-sm" name="reason" required maxlength="150" placeholder="Lý do hủy" value="Hết hạn sử dụng">
                                                    <button class="btn btn-sm btn-outline-danger">Hủy lô</button>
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
    </div>
</div>
@endsection
