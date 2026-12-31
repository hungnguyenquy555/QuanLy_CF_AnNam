@extends('layouts.metis')
@section('title', 'Tài sản & thiết bị · '.$shop['shop_name'])
@section('topbar', 'Quản lý tài sản và thiết bị')

@php($vnd = fn ($amount) => \App\Domains\Shared\MoneyService::formatVnd((int) $amount))

@section('content')
<x-page-header
    title="Tài sản và thiết bị"
    subtitle="Máy pha, máy xay, tủ lạnh, máy làm đá, bàn ghế, dụng cụ, thiết bị POS. Tài sản không bị xóa: đổi tình trạng có lý do hoặc thanh lý, toàn bộ lịch sử được giữ."
/>

<div class="row g-3 mb-4">
    <div class="col-md-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Tài sản đang quản lý</div>
        <div class="h5 mb-0">{{ $summary['active'] }}</div>
        <div class="small text-muted">
            @foreach(['machine', 'furniture', 'equipment'] as $g){{ $groups[$g] }}: {{ $summary['by_group'][$g] }}@if(! $loop->last) · @endif @endforeach
        </div>
    </div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Đang bảo trì / hỏng</div>
        <div class="h5 mb-0 text-warning">{{ $summary['by_status']['maintenance'] }} / {{ $summary['by_status']['broken'] }}</div>
        <div class="small text-muted">Đã thanh lý: {{ $summary['by_status']['disposed'] }}</div>
    </div></div></div>
    @if($withCost)
        <div class="col-md-3"><div class="card h-100"><div class="card-body">
            <div class="text-muted small">Tổng nguyên giá (đang dùng)</div>
            <div class="h5 mb-0">{{ $vnd($summary['cost_total']) }}</div>
            <div class="small text-muted">Khấu hao lũy kế: {{ $vnd($summary['accumulated_total']) }}</div>
        </div></div></div>
        <div class="col-md-3"><div class="card h-100"><div class="card-body">
            <div class="text-muted small">Giá trị còn lại</div>
            <div class="h5 mb-0 text-success">{{ $vnd($summary['book_value_total']) }}</div>
            <div class="small text-muted">Khấu hao đường thẳng theo nhóm</div>
        </div></div></div>
    @endif
</div>

<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <h2 class="h6 mb-0">Cảnh báo bảo trì / vệ sinh đến hạn</h2>
        <form method="get" action="{{ route('d11.index') }}" class="d-flex gap-2 align-items-center">
            <label class="small text-muted" for="warning-days">Báo trước</label>
            <input class="form-control form-control-sm" style="width: 5rem" id="warning-days" type="number" min="1" max="90" name="warning_days" value="{{ $alerts['warning_days'] }}">
            <span class="small text-muted">ngày</span>
            <button class="btn btn-sm btn-outline-primary" type="submit">Áp dụng</button>
        </form>
    </div>
    @if(empty($alerts['overdue']) && empty($alerts['due_soon']))
        <div class="card-body text-center text-muted py-4"><strong>Chưa có dữ liệu</strong><div class="small">Không có lịch bảo trì nào quá hạn hoặc sắp đến hạn.</div></div>
    @else
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th class="ps-3">Tình trạng</th><th>Tài sản</th><th>Công việc</th><th>Ngày hẹn</th><th>Phụ trách</th><th class="pe-3">Nội dung</th></tr></thead>
                <tbody>
                @foreach(array_merge($alerts['overdue'], $alerts['due_soon']) as $item)
                    <tr>
                        <td class="ps-3">
                            @if($item['days_to_due'] < 0)
                                <span class="badge bg-danger-subtle text-danger-emphasis">Quá hạn {{ abs($item['days_to_due']) }} ngày</span>
                            @elseif($item['days_to_due'] === 0)
                                <span class="badge bg-warning-subtle text-warning-emphasis">Hôm nay</span>
                            @else
                                <span class="badge bg-warning-subtle text-warning-emphasis">Còn {{ $item['days_to_due'] }} ngày</span>
                            @endif
                        </td>
                        <td><a href="{{ route('d11.assets.show', $item['asset_id']) }}">{{ $item['asset_code'] }} · {{ $item['asset_name'] }}</a></td>
                        <td>{{ $item['kind_label'] }}</td>
                        <td>{{ \App\Support\VnDate::show($item['scheduled_on']) }}</td>
                        <td>{{ $item['assignee'] ?? '—' }}</td>
                        <td class="pe-3 small">{{ $item['note'] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

@if($warranties->isNotEmpty())
<div class="card mb-4 border-warning">
    <div class="card-header"><h2 class="h6 mb-0">Sắp hết bảo hành trong {{ \App\Domains\Management\Services\D11_Asset\AssetService::WARRANTY_NOTICE_DAYS }} ngày tới</h2></div>
    <ul class="list-group list-group-flush">
        @foreach($warranties as $asset)
        <li class="list-group-item d-flex flex-wrap justify-content-between gap-2">
            <a href="{{ route('d11.assets.show', $asset->id) }}">{{ $asset->code }} · {{ $asset->name }}</a>
            <span>{{ \App\Support\VnDate::show($asset->warranty_until) }} @include('admin.d11.warranty-badge')</span>
        </li>
        @endforeach
    </ul>
</div>
@endif

<div class="card mb-4">
    <div class="card-header"><h2 class="h6 mb-0">Thêm tài sản</h2></div>
    <div class="card-body">
        <form method="post" action="{{ route('d11.assets.store') }}" class="row g-3">
            @csrf
            <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
            <div class="col-md-3">
                <label class="form-label" for="asset-name">Tên tài sản <span class="text-danger">*</span></label>
                <input class="form-control" id="asset-name" name="name" maxlength="120" required placeholder="VD: Máy pha La Marzocco 2 group">
            </div>
            <div class="col-md-3">
                <label class="form-label" for="asset-category">Danh mục <span class="text-danger">*</span></label>
                <select class="form-select" id="asset-category" name="category" required>
                    @foreach($groups as $groupCode => $groupLabel)
                        @if($groupCode !== 'other')
                            <optgroup label="{{ $groupLabel }}">
                                @foreach($categories as $code => $category)
                                    @if($category['group'] === $groupCode)<option value="{{ $code }}">{{ $category['label'] }}</option>@endif
                                @endforeach
                            </optgroup>
                        @endif
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="asset-acquired">Ngày mua <span class="text-danger">*</span></label>
                <input class="form-control" id="asset-acquired" type="date" name="acquired_on" max="{{ now()->toDateString() }}" required>
            </div>
            <div class="col-md-1">
                <label class="form-label" for="asset-qty">Số lượng</label>
                <input class="form-control" id="asset-qty" type="number" name="quantity" min="1" step="1" value="1" required>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="asset-status">Tình trạng</label>
                <select class="form-select" id="asset-status" name="status">
                    @foreach($manualStatuses as $code)<option value="{{ $code }}">{{ $statuses[$code] }}</option>@endforeach
                </select>
            </div>
            @if($withCost)
                <div class="col-md-3">
                    <label class="form-label" for="asset-cost">Nguyên giá (VND, tổng dòng)</label>
                    <input class="form-control" id="asset-cost" type="number" name="cost" min="0" step="1" value="0">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="asset-residual">Giá trị thu hồi ước tính (VND)</label>
                    <input class="form-control" id="asset-residual" type="number" name="residual_value" min="0" step="1" value="0">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="asset-payment">Thanh toán mua</label>
                    <select class="form-select" id="asset-payment" name="payment">
                        @foreach($paymentOptions as $code => $label)<option value="{{ $code }}">{{ $label }}</option>@endforeach
                    </select>
                </div>
            @endif
            <div class="col-md-3">
                <label class="form-label" for="asset-note">Ghi chú</label>
                <input class="form-control" id="asset-note" name="note" maxlength="255">
            </div>
            @include('admin.d11.detail-fields', ['prefix' => 'asset', 'size' => '', 'asset' => null])
            <div class="col-12 d-flex justify-content-between align-items-center flex-wrap gap-2">
                <button class="btn btn-primary" type="submit">Thêm tài sản</button>
                @if($withCost)
                    <span class="small text-muted">Mua tài sản ghi phiếu chi nhóm "Mua sắm tài sản" (không tính thẳng vào chi phí kỳ). Thời gian khấu hao: máy móc {{ $policyMonths['machine'] }} tháng, nội thất &amp; thiết bị {{ $policyMonths['equipment'] }} tháng.</span>
                @endif
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <form method="get" action="{{ route('d11.index') }}" class="row g-2 align-items-end">
            <div class="col-md-3"><input class="form-control form-control-sm" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Tìm tên, mã TS-…, sê-ri, mã POS, vị trí"></div>
            <div class="col-md-2">
                <select class="form-select form-select-sm" name="group">
                    <option value="">Tất cả nhóm</option>
                    @foreach($groups as $key => $label)<option value="{{ $key }}" @selected(($filters['group'] ?? '') === $key)>{{ $label }}</option>@endforeach
                </select>
            </div>
            <div class="col-md-2">
                <select class="form-select form-select-sm" name="status">
                    <option value="">Tất cả tình trạng</option>
                    @foreach($statuses as $key => $label)<option value="{{ $key }}" @selected(($filters['status'] ?? '') === $key)>{{ $label }}</option>@endforeach
                </select>
            </div>
            <div class="col-md-2"><button class="btn btn-sm btn-outline-secondary" type="submit">Lọc</button></div>
        </form>
    </div>
    @if($assets->isEmpty())
        <div class="card-body text-center text-muted py-5"><strong>Chưa có dữ liệu</strong><div class="small mt-1">Chưa có tài sản nào phù hợp.</div></div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead><tr>
                    <th class="ps-3">Mã</th><th>Tên</th><th>Danh mục</th><th class="text-end">SL</th><th>Ngày mua</th>
                    @if($withCost)<th class="text-end">Nguyên giá</th><th class="text-end">Giá trị còn lại</th>@endif
                    <th>Bảo trì kế tiếp</th><th class="pe-3">Tình trạng</th>
                </tr></thead>
                <tbody>
                @foreach($assets as $asset)
                    <tr>
                        <td class="ps-3"><a href="{{ route('d11.assets.show', $asset->id) }}">{{ $asset->code }}</a></td>
                        <td>{{ $asset->name }}@if($asset->serial_number)<div class="small text-muted">Sê-ri: {{ $asset->serial_number }}</div>@endif @include('admin.d11.warranty-badge')</td>
                        <td class="small">{{ $asset->group_label }} · {{ $asset->category_label }}</td>
                        <td class="text-end">{{ $asset->quantity }}</td>
                        <td>{{ \App\Support\VnDate::show($asset->acquired_on) }}</td>
                        @if($withCost)
                            <td class="text-end">{{ $vnd($asset->cost) }}</td>
                            <td class="text-end">{{ $asset->status === 'disposed' ? '—' : $vnd($asset->depreciation['book_value']) }}</td>
                        @endif
                        <td>{{ \App\Support\VnDate::show($asset->next_maintenance_on ? substr($asset->next_maintenance_on, 0, 10) : null) }}</td>
                        <td class="pe-3"><span class="badge bg-secondary-subtle text-secondary-emphasis">{{ $asset->status_label }}</span></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
