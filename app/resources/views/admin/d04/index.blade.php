@extends('layouts.metis')
@section('title', 'Combo · '.$shop['shop_name'])
@section('topbar', 'Combo')

@section('content')
@php
    use App\Domains\Shared\MoneyService;
    $isFiltered = filled($filters['q'] ?? '') || filled($filters['status'] ?? '') || filled($filters['channel'] ?? '');
@endphp

<x-page-header
    title="Combo"
    subtitle="Khai báo các món gộp giá: gồm món nào, giá bao nhiêu, bán ở kênh nào và trong thời gian nào."
>
    <a class="btn btn-outline-secondary" href="{{ route('d04.stats') }}">
        <i class="bi bi-bar-chart-line me-1"></i> Thống kê combo
    </a>
    @if($canEdit)
        <a class="btn btn-primary" href="{{ route('d04.create') }}">
            <i class="bi bi-plus-lg me-1"></i> Tạo combo mới
        </a>
    @endif
</x-page-header>

<div class="alert alert-info" role="note">
    <strong>Combo đang bật sẽ hiện ở nơi bán đã chọn:</strong> màn gọi món, màn POS, mã QR tại bàn và web. Khách mua một combo, quầy pha chế nhận từng món. Combo tự ẩn khi thiếu nguyên liệu hoặc có món ngừng bán.
</div>

<div class="row g-3 mb-4">
    <div class="col-6 col-xl-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="small text-muted">Tổng số combo</div>
                <div class="fs-4 fw-bold">{{ $stats['total'] }}</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="small text-muted">Đang mở bán & đủ hàng</div>
                <div class="fs-4 fw-bold text-success">{{ $stats['sellable'] }}</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="small text-muted">Hết hạn</div>
                <div class="fs-4 fw-bold text-warning">{{ $stats['expired'] }}</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="small text-muted">Đang tạm tắt</div>
                <div class="fs-4 fw-bold text-secondary">{{ $stats['inactive'] }}</div>
            </div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <form method="get" action="{{ route('d04.index') }}" class="row g-2 align-items-center">
            <div class="col-lg-4">
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input class="form-control" type="search" name="q" value="{{ $filters['q'] }}" placeholder="Tìm tên hoặc mã combo...">
                </div>
            </div>
            <div class="col-sm-6 col-lg-3">
                <select class="form-select" name="status" aria-label="Lọc trạng thái">
                    <option value="">Mọi trạng thái</option>
                    <option value="sellable" @selected($filters['status'] === 'sellable')>Khả dụng (đủ hàng & trong hạn)</option>
                    <option value="unavailable" @selected($filters['status'] === 'unavailable')>Không khả dụng</option>
                    <option value="active" @selected($filters['status'] === 'active')>Đang bật</option>
                    <option value="inactive" @selected($filters['status'] === 'inactive')>Đang tắt</option>
                    <option value="scheduled" @selected($filters['status'] === 'scheduled')>Chưa đến giờ bán</option>
                    <option value="expired" @selected($filters['status'] === 'expired')>Đã hết hạn</option>
                </select>
            </div>
            <div class="col-sm-6 col-lg-3">
                <select class="form-select" name="channel" aria-label="Lọc theo kênh">
                    <option value="">Tất cả kênh bán</option>
                    @foreach($availableChannels as $chKey => $chLabel)
                        <option value="{{ $chKey }}" @selected($filters['channel'] === $chKey)>{{ $chLabel }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-lg-2 d-flex gap-2">
                <button class="btn btn-outline-secondary flex-grow-1" type="submit">Lọc</button>
                @if($isFiltered)
                    <a class="btn btn-link px-1 text-nowrap" href="{{ route('d04.index') }}">Bỏ lọc</a>
                @endif
            </div>
        </form>
    </div>

    @if(!$canViewCost)
        <div class="px-3 py-2 border-bottom small text-muted">
            <i class="bi bi-lock me-1"></i>Giá vốn và biên lợi nhuận combo chỉ hiển thị với tài khoản có quyền xem giá vốn.
        </div>
    @endif

    @if($combos->isEmpty())
        <div class="card-body text-center py-5">
            <div class="text-muted fw-semibold mb-1">Chưa có dữ liệu</div>
            <div class="small text-muted">
                {{ $isFiltered ? 'Không tìm thấy combo phù hợp với bộ lọc hiện tại.' : 'Chưa có combo nào được thiết lập.' }}
            </div>
        </div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Mã / Tên combo</th>
                        <th>Thành phần</th>
                        <th>Kênh bán</th>
                        <th>Hiệu lực</th>
                        <th class="text-end">Giá combo</th>
                        <th class="text-end">Giá lẻ / Tiết kiệm</th>
                        @if($canViewCost)
                            <th class="text-end">Giá vốn ước tính</th>
                            <th class="text-end">Lợi nhuận gộp</th>
                        @endif
                        <th>Trạng thái</th>
                        <th class="text-end pe-3">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($combos as $combo)
                        @php
                            $avail = $combo->availability;
                            $cost = $combo->cost_summary ?? null;
                        @endphp
                        <tr>
                            <td class="ps-3">
                                <div class="d-flex align-items-center gap-2">
                                    <span class="badge text-bg-light border font-monospace">{{ $combo->code ?: '—' }}</span>
                                    <span class="badge bg-info-subtle text-info-emphasis">v{{ $combo->version }}</span>
                                </div>
                                <div class="fw-semibold mt-1">
                                    @if($canEdit)
                                        <a href="{{ route('d04.edit', $combo->id) }}" class="text-body">{{ $combo->name }}</a>
                                    @else
                                        {{ $combo->name }}
                                    @endif
                                </div>
                                @if($combo->description)
                                    <div class="small text-muted text-truncate" style="max-width:240px">{{ $combo->description }}</div>
                                @endif
                            </td>
                            <td class="small">
                                @foreach($combo->fixed_items as $item)
                                    <div>
                                        {{ $item->quantity }} × {{ $item->product_name }}
                                        @if($item->size_name) <span class="text-muted">({{ $item->size_name }})</span> @endif
                                    </div>
                                @endforeach
                                @foreach($combo->choice_groups_list as $grp)
                                    <div class="text-primary">
                                        + Tự chọn {{ $grp['name'] }} ({{ $grp['min_select'] }}–{{ $grp['max_select'] }})
                                    </div>
                                @endforeach
                            </td>
                            <td>
                                <div class="d-flex flex-wrap gap-1">
                                    @forelse($combo->channels_list as $ch)
                                        <span class="badge text-bg-light border">{{ $availableChannels[$ch] ?? $ch }}</span>
                                    @empty
                                        <span class="text-muted small">Chưa gắn kênh</span>
                                    @endforelse
                                </div>
                            </td>
                            <td class="small">
                                @if($combo->starts_at || $combo->ends_at)
                                    <div>Từ: {{ $combo->starts_at ? \Carbon\Carbon::parse($combo->starts_at)->format('d/m/Y H:i') : 'Ngay lập tức' }}</div>
                                    <div>Đến: {{ $combo->ends_at ? \Carbon\Carbon::parse($combo->ends_at)->format('d/m/Y H:i') : 'Không giới hạn' }}</div>
                                @else
                                    <span class="text-muted">Luôn áp dụng</span>
                                @endif
                            </td>
                            <td class="text-end fw-semibold text-nowrap">{{ $combo->formatted_price }}</td>
                            <td class="text-end small text-nowrap">
                                <div>Lẻ: {{ $combo->formatted_retail_price }}</div>
                                <div class="text-success">Giảm: {{ $combo->formatted_savings }}</div>
                            </td>
                            @if($canViewCost)
                                <td class="text-end text-nowrap">
                                    @if($cost && $cost['estimated_cost'] !== null)
                                        {{ $cost['formatted_estimated_cost'] }}
                                    @else
                                        <span class="text-muted small">Chưa có dữ liệu</span>
                                    @endif
                                </td>
                                <td class="text-end text-nowrap">
                                    @if($cost && $cost['estimated_gross_profit'] !== null)
                                        <div>{{ $cost['formatted_gross_profit'] }}</div>
                                        @if($cost['gross_margin_pct'] !== null)
                                            <span class="badge text-bg-light border">{{ $cost['gross_margin_pct'] }}%</span>
                                        @endif
                                    @else
                                        <span class="text-muted small">Chưa có dữ liệu</span>
                                    @endif
                                </td>
                            @endif
                            <td>
                                @if($avail['sellable'])
                                    <span class="badge bg-success-subtle text-success-emphasis">Đang bán</span>
                                @elseif(!$combo->active)
                                    <span class="badge bg-secondary-subtle text-secondary-emphasis">Tạm tắt</span>
                                @elseif($avail['schedule_status'] === 'expired')
                                    <span class="badge bg-warning-subtle text-warning-emphasis">Hết hạn</span>
                                @elseif($avail['schedule_status'] === 'scheduled')
                                    <span class="badge bg-info-subtle text-info-emphasis">Chưa mở</span>
                                @else
                                    <span class="badge bg-danger-subtle text-danger-emphasis">Hết hàng / NL</span>
                                @endif
                            </td>
                            <td class="text-end pe-3 text-nowrap">
                                @if($canEdit)
                                    <a class="btn btn-sm btn-outline-primary" href="{{ route('d04.edit', $combo->id) }}">Sửa</a>
                                    <form method="post" action="{{ route('d04.toggle-active', $combo->id) }}" class="d-inline">
                                        @csrf
                                        <button class="btn btn-sm btn-outline-secondary" type="submit">
                                            {{ $combo->active ? 'Tắt' : 'Bật' }}
                                        </button>
                                    </form>
                                @else
                                    <span class="text-muted small">Chỉ xem</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
