@extends('layouts.metis')
@section('title', 'Quản lý khuyến mãi · '.$shop['shop_name'])
@section('topbar', 'Quản lý khuyến mãi (E03)')

@section('content')
@php
    use App\Domains\Shared\MoneyService;
    $isFiltered = filled($filters['q'] ?? '') || filled($filters['status'] ?? '') || filled($filters['kind'] ?? '');
@endphp

<x-page-header
    title="Quản lý khuyến mãi (E03)"
    subtitle="Thiết lập quy tắc giảm giá, mua X tặng Y, khuyến mãi combo, Happy Hour, ngân sách và cộng dồn ưu đãi."
>
    <a class="btn btn-outline-secondary" href="{{ route('e03.stats') }}">
        <i class="bi bi-bar-chart-line me-1"></i> Thống kê hiệu quả
    </a>
    @if($canManage)
        <a class="btn btn-primary" href="{{ route('e03.create') }}">
            <i class="bi bi-plus-lg me-1"></i> Tạo khuyến mãi
        </a>
    @endif
</x-page-header>

<ul class="nav nav-pills mb-3 gap-1">
    <li class="nav-item"><a class="nav-link active" href="{{ route('e03.index') }}">Danh sách chương trình</a></li>
    @if($canManage)
        <li class="nav-item"><a class="nav-link" href="{{ route('e03.create') }}">Tạo chương trình mới</a></li>
    @endif
    <li class="nav-item"><a class="nav-link" href="{{ route('e03.stats') }}">Thống kê hiệu quả</a></li>
</ul>

<div class="row g-3 mb-4">
    <div class="col-6 col-xl-3">
        <div class="card h-100"><div class="card-body">
            <div class="small text-muted">Tổng chương trình</div>
            <div class="fs-4 fw-bold">{{ $stats['total'] }}</div>
        </div></div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="card h-100"><div class="card-body">
            <div class="small text-muted">Đang chạy</div>
            <div class="fs-4 fw-bold text-success">{{ $stats['active'] }}</div>
        </div></div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="card h-100"><div class="card-body">
            <div class="small text-muted">Bản nháp</div>
            <div class="fs-4 fw-bold text-secondary">{{ $stats['draft'] }}</div>
        </div></div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="card h-100"><div class="card-body">
            <div class="small text-muted">Tạm dừng</div>
            <div class="fs-4 fw-bold text-warning">{{ $stats['paused'] }}</div>
        </div></div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <form method="get" action="{{ route('e03.index') }}" class="row g-2 align-items-center">
            <div class="col-lg-4">
                <input class="form-control form-control-sm" type="search" name="q" value="{{ $filters['q'] }}" placeholder="Tìm theo mã hoặc tên chương trình...">
            </div>
            <div class="col-sm-6 col-lg-3">
                <select class="form-select form-select-sm" name="status" aria-label="Lọc trạng thái">
                    <option value="">Mọi trạng thái</option>
                    @foreach($statuses as $sKey => $sLabel)
                        <option value="{{ $sKey }}" @selected($filters['status'] === $sKey)>{{ $sLabel }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-sm-6 col-lg-3">
                <select class="form-select form-select-sm" name="kind" aria-label="Lọc loại khuyến mãi">
                    <option value="">Mọi loại khuyến mãi</option>
                    @foreach($kinds as $kKey => $kLabel)
                        <option value="{{ $kKey }}" @selected($filters['kind'] === $kKey)>{{ $kLabel }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-lg-2 d-flex gap-2">
                <button class="btn btn-sm btn-outline-secondary flex-grow-1" type="submit">Lọc</button>
                @if($isFiltered)
                    <a class="btn btn-sm btn-link px-1 text-nowrap" href="{{ route('e03.index') }}">Bỏ lọc</a>
                @endif
            </div>
        </form>
    </div>

    @if($promotions->isEmpty())
        <div class="card-body text-center py-5">
            <div class="fw-semibold text-muted">Chưa có dữ liệu</div>
            <div class="small text-muted mt-1">
                {{ $isFiltered ? 'Không có chương trình khuyến mãi nào phù hợp bộ lọc.' : 'Chưa có chương trình khuyến mãi nào được tạo.' }}
            </div>
        </div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Mã / Tên</th>
                        <th>Loại &amp; Ưu đãi</th>
                        <th>Ưu tiên / Cộng dồn</th>
                        <th>Lượt dùng / Ngân sách</th>
                        <th>Hiệu lực</th>
                        <th>Trạng thái</th>
                        @if($canManage)
                            <th class="pe-3 text-end">Thao tác</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach($promotions as $promo)
                        <tr>
                            <td class="ps-3">
                                <span class="badge text-bg-light border font-monospace">{{ $promo->code }}</span>
                                <span class="badge bg-info-subtle text-info-emphasis">v{{ $promo->version }}</span>
                                <div class="fw-semibold mt-1">{{ $promo->name }}</div>
                            </td>
                            <td class="small">
                                <div>{{ $promo->kind_label }}</div>
                                <div class="text-muted">
                                    @if($promo->kind === 'percent')
                                        Giảm {{ $promo->value }}%
                                        @if($promo->max_discount) (tối đa {{ MoneyService::formatVnd((int) $promo->max_discount) }}) @endif
                                    @elseif($promo->kind === 'fixed_amount')
                                        Giảm {{ MoneyService::formatVnd((int) $promo->value) }}
                                    @elseif($promo->kind === 'buy_x_get_y')
                                        @php($bxy = $promo->conditions_decoded['buy_x_get_y'] ?? [])
                                        Mua {{ $bxy['buy_qty'] ?? 1 }} tặng {{ $bxy['get_qty'] ?? 1 }}
                                    @else
                                        Giảm {{ ($promo->conditions_decoded['combo_discount_mode'] ?? 'fixed_amount') === 'percent' ? $promo->value.'%' : MoneyService::formatVnd((int) $promo->value) }}
                                    @endif
                                    @if((int) $promo->min_order > 0)
                                        · Đơn từ {{ MoneyService::formatVnd((int) $promo->min_order) }}
                                    @endif
                                </div>
                            </td>
                            <td class="small">
                                <div>Ưu tiên: <strong>{{ $promo->priority }}</strong></div>
                                <div>
                                    @if($promo->stackable)
                                        <span class="badge bg-primary-subtle text-primary-emphasis">Cho phép cộng dồn</span>
                                    @else
                                        <span class="badge bg-light text-dark border">Không cộng dồn</span>
                                    @endif
                                </div>
                            </td>
                            <td class="small">
                                <div>Lượt: {{ $promo->usage_count }} / {{ $promo->usage_limit ?? 'Không giới hạn' }}</div>
                                <div>Ngân sách: {{ MoneyService::formatVnd((int) $promo->budget_used) }} / {{ $promo->budget_limit !== null ? MoneyService::formatVnd((int) $promo->budget_limit) : 'Không giới hạn' }}</div>
                            </td>
                            <td class="small">
                                <div>Từ: {{ $promo->starts_at ? \Carbon\CarbonImmutable::parse($promo->starts_at)->format('d/m/Y H:i') : 'Ngay' }}</div>
                                <div>Đến: {{ $promo->ends_at ? \Carbon\CarbonImmutable::parse($promo->ends_at)->format('d/m/Y H:i') : 'Không hạn' }}</div>
                            </td>
                            <td>
                                @if($promo->status === 'active')
                                    <span class="badge bg-success-subtle text-success-emphasis">Đang chạy</span>
                                @elseif($promo->status === 'paused')
                                    <span class="badge bg-warning-subtle text-warning-emphasis">Tạm dừng</span>
                                @else
                                    <span class="badge bg-secondary-subtle text-secondary-emphasis">Bản nháp</span>
                                @endif
                            </td>
                            @if($canManage)
                                <td class="pe-3 text-end text-nowrap">
                                    <a class="btn btn-sm btn-outline-primary" href="{{ route('e03.edit', $promo->id) }}">Chi tiết / Sửa</a>
                                    @if($promo->status !== 'active')
                                        <form method="post" action="{{ route('e03.activate', $promo->id) }}" class="d-inline">
                                            @csrf
                                            <button class="btn btn-sm btn-outline-success" type="submit">Kích hoạt</button>
                                        </form>
                                    @else
                                        <form method="post" action="{{ route('e03.pause', $promo->id) }}" class="d-inline">
                                            @csrf
                                            <button class="btn btn-sm btn-outline-warning" type="submit">Tạm dừng</button>
                                        </form>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
