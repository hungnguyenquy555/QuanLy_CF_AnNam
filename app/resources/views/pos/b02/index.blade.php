@extends('layouts.metis')
@section('title', 'Quản lý bàn & khu vực · '.$shop['shop_name'])
@section('topbar', 'Bàn & Khu vực')

@section('content')
@php
    $canAdmin = \App\Domains\Shared\RbacService::hasAnyRole(['owner', 'manager']);
    $canOperate = \App\Domains\Shared\RbacService::hasAnyRole(['owner', 'manager', 'cashier', 'waiter']);
    $canLock = \App\Domains\Shared\RbacService::hasAnyRole(['owner', 'manager', 'cashier']);
@endphp

<x-page-header title="Sơ đồ bàn & khu vực" subtitle="{{ ($branch->name ?? 'Cơ sở chính') }} · Theo dõi trạng thái bàn, thời gian sử dụng và thao tác phiên phục vụ.">
    @if($canAdmin)
        <a class="btn btn-primary" href="{{ route('b02.manage') }}">
            <i class="bi bi-sliders me-1"></i> Thiết lập khu vực, bàn & QR
        </a>
    @endif
</x-page-header>

{{-- Bộ lọc theo tầng, khu vực, trạng thái và từ khóa --}}
<div class="card mb-3">
    <div class="card-body py-2">
        <form method="get" action="{{ route('b02.index') }}" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small mb-1" for="filter-q">Tìm bàn</label>
                <input class="form-control form-control-sm" id="filter-q" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Tên bàn, mã bàn...">
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1" for="filter-floor">Tầng</label>
                <select class="form-select form-select-sm" id="filter-floor" name="floor">
                    <option value="">Tất cả tầng</option>
                    @foreach($floors as $fl)
                        <option value="{{ $fl }}" @selected(($filters['floor'] ?? '') === $fl)>{{ $fl }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small mb-1" for="filter-area">Khu vực</label>
                <select class="form-select form-select-sm" id="filter-area" name="area_id">
                    <option value="">Tất cả khu vực</option>
                    @foreach($activeAreas as $ar)
                        <option value="{{ $ar->id }}" @selected((int) ($filters['area_id'] ?? 0) === (int) $ar->id)>{{ $ar->name }}@if($ar->floor) ({{ $ar->floor }})@endif</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1" for="filter-status">Trạng thái</label>
                <select class="form-select form-select-sm" id="filter-status" name="status">
                    <option value="">Tất cả trạng thái</option>
                    @foreach($statusMeta as $key => $meta)
                        <option value="{{ $key }}" @selected(($filters['status'] ?? '') === $key)>{{ $meta['label'] }} ({{ $counts[$key] ?? 0 }})</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2 d-flex gap-1">
                <button class="btn btn-sm btn-outline-primary flex-grow-1" type="submit"><i class="bi bi-funnel me-1"></i>Lọc</button>
                <a class="btn btn-sm btn-outline-secondary" href="{{ route('b02.index') }}">Đặt lại</a>
            </div>
        </form>
    </div>
</div>

@if($guestCalls->isNotEmpty())
<div class="card mb-3 border-warning">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0"><i class="bi bi-bell-fill text-warning me-1"></i>Khách đang gọi</h2>
        <span class="badge bg-warning-subtle text-warning-emphasis">{{ $guestCalls->count() }}</span>
    </div>
    <ul class="list-group list-group-flush">
        @foreach($guestCalls as $call)
        <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span><strong>{{ $call->table_name }}</strong> · {{ \App\Http\Controllers\TableController::REQUEST_LABELS[$call->type] ?? 'Khách gọi' }} <span class="text-muted small">{{ \Carbon\Carbon::parse($call->created_at)->diffForHumans() }}</span></span>
            <form method="post" action="{{ route('staff.requests.done', $call->id) }}">@csrf <button class="btn btn-sm btn-outline-dark">Đã xử lý</button></form>
        </li>
        @endforeach
    </ul>
</div>
@endif

{{-- Thanh đếm nhanh theo trạng thái --}}
<div class="d-flex flex-wrap gap-2 mb-3">
    @foreach($statusMeta as $key => $meta)
        <a href="{{ route('b02.index', array_filter(['status' => $key, 'area_id' => $filters['area_id'] ?? null, 'floor' => $filters['floor'] ?? null])) }}"
           class="badge text-decoration-none py-2 px-3 {{ $meta['badge'] }} {{ ($filters['status'] ?? '') === $key ? 'border border-dark' : '' }}">
            <i class="bi {{ $meta['icon'] }} me-1"></i>{{ $meta['label'] }}: <strong>{{ $counts[$key] ?? 0 }}</strong>
        </a>
    @endforeach
</div>

@if($areaGroups->isEmpty())
    <div class="card">
        <div class="card-body text-center py-5 text-muted">
            <i class="bi bi-grid-3x3-gap fs-1 d-block mb-2"></i>
            <strong>Chưa có dữ liệu</strong>
            <p class="mb-0 small">Không có bàn nào phù hợp bộ lọc hoặc chưa thiết lập bàn trong khu vực.</p>
        </div>
    </div>
@else
    @foreach($areaGroups as $group)
        <div class="card mb-4">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <h2 class="h6 mb-0">
                        {{ $group->name }}
                        @if(!empty($group->floor))
                            <span class="badge bg-light text-dark border ms-1">{{ $group->floor }}</span>
                        @endif
                    </h2>
                    @if(!empty($group->description))
                        <small class="text-muted">{{ $group->description }}</small>
                    @endif
                </div>
                <span class="badge text-bg-light border">{{ $group->tables->count() }} bàn</span>
            </div>
            <div class="card-body">
                <div class="row g-3">
                    @foreach($group->tables as $table)
                        <div class="col-6 col-md-4 col-lg-3">
                            <div class="border rounded-3 p-3 h-100 d-flex flex-column justify-content-between bg-body">
                                <div>
                                    <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                        <div>
                                            <a href="{{ route('b02.tables.show', $table->id) }}" class="fw-bold text-decoration-none fs-6">
                                                {{ $table->name }}
                                            </a>
                                            @if($table->code)
                                                <div class="small text-muted">{{ $table->code }}</div>
                                            @endif
                                        </div>
                                        <span class="badge {{ $table->status_meta['badge'] }}">
                                            <i class="bi {{ $table->status_meta['icon'] }} me-1"></i>{{ $table->status_meta['label'] }}
                                        </span>
                                    </div>

                                    <div class="small text-muted mb-2">
                                        <span><i class="bi bi-people me-1"></i>{{ $table->capacity ? $table->capacity.' ghế' : 'Chưa đặt ghế' }}</span>
                                        @if($table->pos_x !== null && $table->pos_y !== null)
                                            <span class="ms-2"><i class="bi bi-geo-alt me-1"></i>({{ $table->pos_x }}, {{ $table->pos_y }})</span>
                                        @endif
                                    </div>

                                    @if($table->session_id)
                                        <div class="small mb-2">
                                            <div><i class="bi bi-clock me-1"></i>Đang dùng: <strong>{{ $table->using_duration_label }}</strong></div>
                                            @if($table->guests_count)
                                                <div><i class="bi bi-person-check me-1"></i>{{ $table->guests_count }} khách</div>
                                            @endif
                                            @if(!empty($table->joined_names))
                                                <div class="text-secondary"><i class="bi bi-link-45deg me-1"></i>Ghép cùng: {{ implode(', ', $table->joined_names) }}</div>
                                            @endif
                                            @if($table->outstanding > 0)
                                                <div class="text-danger fw-semibold mt-1">Còn nợ: {{ \App\Domains\Shared\MoneyService::formatVnd($table->outstanding) }}</div>
                                            @elseif($table->payable > 0)
                                                <div class="text-success fw-semibold mt-1">Đã thanh toán đủ</div>
                                            @endif
                                        </div>
                                    @elseif($table->joined_host_name)
                                        <div class="small text-secondary mb-2">
                                            <i class="bi bi-link-45deg me-1"></i>Đang ghép với <strong>{{ $table->joined_host_name }}</strong>
                                        </div>
                                    @elseif($table->locked_at)
                                        <div class="small text-danger mb-2">
                                            <i class="bi bi-exclamation-triangle me-1"></i>{{ $table->lock_reason }}
                                        </div>
                                    @elseif($table->next_reservation)
                                        <div class="small text-info-emphasis mb-2">
                                            <i class="bi bi-calendar-event me-1"></i>Đặt lúc {{ \Carbon\Carbon::parse($table->next_reservation->reserved_at)->format('H:i') }} · {{ $table->next_reservation->name }} ({{ $table->next_reservation->guests }} khách)
                                        </div>
                                    @endif
                                </div>

                                <div class="d-flex flex-wrap gap-1 pt-2 border-top">
                                    <a href="{{ route('b02.tables.show', $table->id) }}" class="btn btn-sm btn-outline-primary flex-grow-1">Chi tiết</a>
                                    @if($canOperate && $table->board_status === 'free')
                                        <form method="post" action="{{ route('b02.tables.open', $table->id) }}" class="d-inline">
                                            @csrf
                                            <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                            <button type="submit" class="btn btn-sm btn-success">Mở phiên</button>
                                        </form>
                                    @endif
                                    @if($canLock && $table->board_status === 'locked')
                                        <form method="post" action="{{ route('b02.tables.unlock', $table->id) }}" class="d-inline">
                                            @csrf
                                            <button type="submit" class="btn btn-sm btn-outline-warning">Mở khóa</button>
                                        </form>
                                    @endif
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    @endforeach
@endif

{{-- Lát cắt V1 đặt bàn sắp tới (B02.20) --}}
<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0"><i class="bi bi-calendar-check me-2"></i>Lịch đặt bàn sắp tới</h2>
        <span class="badge text-bg-light border">{{ $upcomingReservations->count() }} lịch</span>
    </div>
    <div class="card-body">
        @if($upcomingReservations->isEmpty())
            <p class="text-muted mb-0">Chưa có dữ liệu</p>
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Mã</th>
                            <th>Khách</th>
                            <th>Giờ đặt</th>
                            <th>Số khách</th>
                            <th>Bàn đã gán</th>
                            <th>Trạng thái</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($upcomingReservations as $res)
                            <tr>
                                <td class="fw-semibold">{{ $res->code }}</td>
                                <td>{{ $res->name }} · {{ $res->phone }}</td>
                                <td>{{ \Carbon\Carbon::parse($res->reserved_at)->format('d/m H:i') }}</td>
                                <td>{{ $res->guests }}</td>
                                <td>{{ $res->cafe_table_id ? 'Bàn #'.$res->cafe_table_id : 'Chưa gán bàn' }}</td>
                                <td><span class="badge bg-light text-dark border">{{ $res->status }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
@endsection
