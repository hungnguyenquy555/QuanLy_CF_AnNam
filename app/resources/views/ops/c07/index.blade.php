@extends('layouts.metis')
@section('title', 'Quản lý đặt bàn · '.$shop['shop_name'])
@section('topbar', 'Đặt bàn & Tiếp nhận khách (C07)')

@section('content')
@php
    $tones = [
        'pending' => 'warning',
        'confirmed' => 'primary',
        'rejected' => 'danger',
        'cancelled' => 'secondary',
        'arrived' => 'success',
        'no_show' => 'dark',
    ];
    $confirmedCount = $reservations->where('status', 'confirmed')->count();
    $arrivedCount = $reservations->where('status', 'arrived')->count();
    $pendingCount = $pending->count();
@endphp

<x-page-header title="Đặt bàn & Tiếp nhận khách" subtitle="Tiếp nhận đặt bàn từ website và tại quầy, phân bổ bàn, tiền cọc và danh sách khách chờ.">
    <a class="btn btn-sm btn-outline-secondary" href="{{ route('c07.stats') }}"><i class="bi bi-bar-chart me-1"></i>Thống kê sử dụng bàn</a>
</x-page-header>

<div class="stat-strip mb-4">
    <div class="stat {{ $pendingCount > 0 ? 'is-alert' : '' }}">
        <span class="stat-label">Chờ xác nhận</span>
        <span class="stat-value">{{ $pendingCount }}</span>
    </div>
    <div class="stat">
        <span class="stat-label">Đã xác nhận trong kỳ</span>
        <span class="stat-value">{{ $confirmedCount }}</span>
    </div>
    <div class="stat">
        <span class="stat-label">Khách đã đến</span>
        <span class="stat-value">{{ $arrivedCount }}</span>
    </div>
    <div class="stat">
        <span class="stat-label">Khách đang chờ bàn</span>
        <span class="stat-value">{{ $waitingGuests->count() }}</span>
    </div>
</div>

<div class="card mb-4">
    <div class="card-body">
        <form method="get" action="{{ route('c07.index') }}" class="row g-2 align-items-end">
            <div class="col-md-2">
                <label class="form-label small mb-1" for="c07-view">Chế độ xem</label>
                <select class="form-select form-select-sm" id="c07-view" name="view">
                    <option value="day" @selected($view === 'day')>Theo ngày</option>
                    <option value="week" @selected($view === 'week')>Theo tuần</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1" for="c07-date">Ngày</label>
                <input class="form-control form-control-sm" id="c07-date" type="date" name="date" value="{{ $filters['date'] }}">
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1" for="c07-area">Khu vực</label>
                <select class="form-select form-select-sm" id="c07-area" name="area_id">
                    <option value="">Tất cả khu vực</option>
                    @foreach($areas as $area)
                        <option value="{{ $area->id }}" @selected((string) $area->id === $filters['area_id'])>{{ $area->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1" for="c07-status">Trạng thái</label>
                <select class="form-select form-select-sm" id="c07-status" name="status">
                    <option value="">Tất cả trạng thái</option>
                    @foreach($statuses as $key => $label)
                        <option value="{{ $key }}" @selected($key === $filters['status'])>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1" for="c07-q">Tìm mã / tên / SĐT</label>
                <input class="form-control form-control-sm" id="c07-q" type="search" name="q" value="{{ $filters['q'] }}" placeholder="DB-..., tên, SĐT">
            </div>
            <div class="col-md-2 d-flex gap-1">
                <button class="btn btn-sm btn-primary flex-grow-1" type="submit">Lọc</button>
                <a class="btn btn-sm btn-outline-secondary" href="{{ route('c07.index') }}">Đặt lại</a>
            </div>
        </form>
        <div class="small text-muted mt-2">
            Sức chứa toàn quán: <strong>{{ $capacity }}</strong> chỗ · Thời lượng giữ bàn: <strong>{{ $durationMinutes }}</strong> phút
            @if($bufferMinutes > 0)· Đệm: <strong>{{ $bufferMinutes }}</strong> phút @endif
        </div>
    </div>
</div>

<details class="card mb-4">
    <summary class="card-header fw-semibold">Tạo đặt bàn trực tiếp tại quầy</summary>
    <form class="card-body row g-3" method="post" action="{{ route('c07.store') }}">
        @csrf
        <input type="hidden" name="staff_request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
        <div class="col-md-3">
            <label class="form-label small mb-1" for="new-name">Tên khách</label>
            <input class="form-control form-control-sm" id="new-name" name="name" maxlength="80" required>
        </div>
        <div class="col-md-3">
            <label class="form-label small mb-1" for="new-phone">Số điện thoại</label>
            <input class="form-control form-control-sm" id="new-phone" name="phone" maxlength="20" required>
        </div>
        <div class="col-md-3">
            <label class="form-label small mb-1" for="new-at">Thời gian đến</label>
            <input class="form-control form-control-sm" id="new-at" type="datetime-local" name="reserved_at" required>
        </div>
        <div class="col-md-1">
            <label class="form-label small mb-1" for="new-guests">Số khách</label>
            <input class="form-control form-control-sm" id="new-guests" type="number" name="guests" min="1" max="100" required>
        </div>
        <div class="col-md-2">
            <label class="form-label small mb-1" for="new-area">Khu vực</label>
            <select class="form-select form-select-sm" id="new-area" name="area_id">
                <option value="">Bất kỳ</option>
                @foreach($areas as $area)
                    <option value="{{ $area->id }}">{{ $area->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small mb-1" for="new-deposit">Cọc yêu cầu (VND)</label>
            <input class="form-control form-control-sm" id="new-deposit" type="number" name="deposit_required" min="0" value="0">
        </div>
        <div class="col-md-6">
            <label class="form-label small mb-1" for="new-note">Ghi chú của khách</label>
            <input class="form-control form-control-sm" id="new-note" name="note" maxlength="300">
        </div>
        <div class="col-md-3 d-flex align-items-end">
            <button class="btn btn-sm btn-primary w-100" type="submit">Tạo lịch đặt bàn</button>
        </div>
    </form>
</details>

<div class="row g-4">
    <div class="col-xl-4">
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0">Yêu cầu chờ xác nhận</h2>
                <span class="badge text-bg-warning">{{ $pendingCount }}</span>
            </div>
            @if($pending->isEmpty())
                <div class="card-body text-muted small">Chưa có dữ liệu yêu cầu chờ xác nhận.</div>
            @else
                <ul class="list-group list-group-flush">
                    @foreach($pending as $booking)
                        @php($at = \Carbon\CarbonImmutable::parse((string) $booking->reserved_at))
                        <li class="list-group-item">
                            <div class="d-flex justify-content-between align-items-start">
                                <strong>{{ $at->format('H:i d/m') }}</strong>
                                <a class="badge bg-light text-body border font-monospace text-decoration-none" href="{{ route('c07.show', $booking->id) }}">{{ $booking->code }}</a>
                            </div>
                            <div class="mt-1">{{ $booking->name }} · {{ $booking->phone }}</div>
                            <div class="small text-muted">
                                {{ $booking->guests }} khách
                                @if(!empty($booking->area_name))· {{ $booking->area_name }} @endif
                            </div>
                            @if($booking->note)
                                <div class="small text-muted">Ghi chú: {{ $booking->note }}</div>
                            @endif
                            <div class="small {{ $booking->fits ? 'text-muted' : 'text-danger fw-semibold' }}">
                                Đã giữ {{ $booking->seats_taken }}/{{ $booking->area_capacity }} chỗ
                                {{ $booking->fits ? '' : '· Không đủ chỗ' }}
                            </div>
                            @if($canDecide)
                                <div class="d-flex gap-2 mt-2">
                                    <form method="post" action="{{ route('c07.confirm', $booking->id) }}" class="flex-grow-1">
                                        @csrf
                                        <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                                        <button class="btn btn-sm btn-primary w-100" type="submit" @disabled(!$booking->fits)>Xác nhận</button>
                                    </form>
                                    <a class="btn btn-sm btn-outline-secondary" href="{{ route('c07.show', $booking->id) }}">Chi tiết</a>
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>

        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0">Danh sách khách chờ</h2>
                <span class="badge text-bg-secondary">{{ $waitingGuests->count() }}</span>
            </div>
            <div class="card-body">
                <form class="row g-2 mb-3" method="post" action="{{ route('c07.waiting.store') }}">
                    @csrf
                    <div class="col-5">
                        <input class="form-control form-control-sm" name="name" placeholder="Tên khách" maxlength="80" required>
                    </div>
                    <div class="col-4">
                        <input class="form-control form-control-sm" name="phone" placeholder="SĐT" maxlength="25">
                    </div>
                    <div class="col-3">
                        <input class="form-control form-control-sm" name="guests" type="number" min="1" max="100" placeholder="Số khách" required>
                    </div>
                    <div class="col-12">
                        <button class="btn btn-sm btn-outline-primary w-100" type="submit">Thêm vào hàng chờ</button>
                    </div>
                </form>

                @if($waitingGuests->isEmpty())
                    <div class="text-muted small">Chưa có dữ liệu khách chờ.</div>
                @else
                    @foreach($waitingGuests as $guest)
                        <div class="border-top py-2">
                            <div class="d-flex justify-content-between align-items-center">
                                <strong>#{{ $guest->id }} {{ $guest->name }}</strong>
                                <span class="badge text-bg-{{ $guest->status === 'called' ? 'info' : 'secondary' }}">{{ $waitingLabels[$guest->status] ?? $guest->status }}</span>
                            </div>
                            <div class="small text-muted mb-1">{{ $guest->guests }} khách @if($guest->phone)· {{ $guest->phone }} @endif</div>
                            <form class="d-flex gap-1 flex-wrap" method="post" action="{{ route('c07.waiting.update', $guest->id) }}">
                                @csrf
                                <button class="btn btn-sm btn-outline-primary" name="status" value="called" type="submit">Gọi khách</button>
                                <button class="btn btn-sm btn-outline-success" name="status" value="seated" type="submit">Xếp bàn</button>
                                <button class="btn btn-sm btn-outline-secondary" name="status" value="cancelled" type="submit">Hủy</button>
                            </form>
                        </div>
                    @endforeach
                @endif
            </div>
        </div>
    </div>

    <div class="col-xl-8">
        @if($view === 'week' && $weekDays !== [])
            <div class="row g-2 mb-3">
                @foreach($weekDays as $daySummary)
                    <div class="col">
                        <a class="card text-decoration-none {{ $daySummary['date'] === $filters['date'] ? 'border-primary' : '' }}"
                           href="{{ route('c07.index', ['view' => 'day', 'date' => $daySummary['date'], 'area_id' => $filters['area_id'], 'status' => $filters['status'], 'q' => $filters['q']]) }}">
                            <div class="card-body p-2 text-center">
                                <div class="small fw-semibold">{{ $daySummary['label'] }}</div>
                                <div class="small text-muted">{{ $daySummary['count'] }} lịch · {{ $daySummary['guests'] }} khách</div>
                            </div>
                        </a>
                    </div>
                @endforeach
            </div>
        @endif

        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0">
                    @if($view === 'week')
                        Lịch đặt bàn tuần {{ $start->format('d/m') }} – {{ $end->format('d/m/Y') }}
                    @else
                        Lịch đặt bàn ngày {{ $start->format('d/m/Y') }}
                    @endif
                </h2>
                <span class="small text-muted">{{ $reservations->count() }} lịch</span>
            </div>
            @if($reservations->isEmpty())
                <div class="card-body text-muted small">Chưa có dữ liệu đặt bàn trong khoảng thời gian này.</div>
            @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th class="ps-3">Thời gian</th>
                                <th>Mã</th>
                                <th>Khách hàng</th>
                                <th class="text-end">Khách</th>
                                <th>Khu vực / Bàn</th>
                                <th class="text-end">Tiền cọc</th>
                                <th>Trạng thái</th>
                                <th class="pe-3 text-end">Thao tác</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($reservations as $booking)
                                @php($at = \Carbon\CarbonImmutable::parse((string) $booking->reserved_at))
                                <tr>
                                    <td class="ps-3">{{ $at->format('H:i d/m') }}</td>
                                    <td class="font-monospace small">{{ $booking->code }}</td>
                                    <td>
                                        <div class="fw-semibold">{{ $booking->name }}</div>
                                        <div class="small text-muted">{{ $booking->phone }}</div>
                                    </td>
                                    <td class="text-end">{{ $booking->guests }}</td>
                                    <td>
                                        <div>{{ $booking->area_name ?: 'Bất kỳ' }}</div>
                                        <div class="small text-muted">
                                            {{ $booking->table_names !== [] ? implode(' + ', $booking->table_names) : 'Chưa xếp bàn' }}
                                        </div>
                                    </td>
                                    <td class="text-end small">
                                        {{ number_format((int) $booking->deposit_paid, 0, ',', '.') }}
                                        @if((int) $booking->deposit_required > 0)
                                            / {{ number_format((int) $booking->deposit_required, 0, ',', '.') }}
                                        @endif
                                        ₫
                                    </td>
                                    <td>
                                        <span class="badge text-bg-{{ $tones[$booking->status] ?? 'secondary' }}">{{ $booking->status_label }}</span>
                                    </td>
                                    <td class="pe-3 text-end">
                                        <a class="btn btn-sm btn-outline-primary" href="{{ route('c07.show', $booking->id) }}">Quản lý</a>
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
@endsection
