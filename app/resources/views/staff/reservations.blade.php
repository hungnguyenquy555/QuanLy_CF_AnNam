@extends('layouts.metis')
@section('title', 'Đặt bàn · '.$shop['shop_name'])
@section('topbar', 'Đặt bàn')
@section('content')
@include('staff.partials.reception')
@php
    $weekdays = ['Chủ nhật', 'Thứ hai', 'Thứ ba', 'Thứ tư', 'Thứ năm', 'Thứ sáu', 'Thứ bảy'];
    $tones = ['pending' => 'warning', 'confirmed' => 'primary', 'rejected' => 'danger', 'cancelled' => 'secondary', 'arrived' => 'success', 'no_show' => 'dark'];
    $active = $reservations->whereNotIn('status', ['rejected', 'cancelled']);
    $confirmedGuests = (int) $reservations->where('status', 'confirmed')->sum('guests');
    $arrivedGuests = (int) $reservations->where('status', 'arrived')->sum('guests');
    $dayPending = $reservations->where('status', 'pending')->count();
@endphp
<x-page-header title="Đặt bàn" subtitle="Xác nhận yêu cầu đặt bàn từ website và theo dõi khách đến trong ngày.">
    <x-slot:meta>
        @if($pending->isNotEmpty())
            <span class="badge bg-warning-subtle text-warning-emphasis"><i class="bi bi-hourglass-split me-1"></i>{{ $pending->count() }} chờ xác nhận</span>
        @else
            <span class="badge bg-success-subtle text-success-emphasis"><i class="bi bi-check2 me-1"></i>Không có yêu cầu chờ</span>
        @endif
    </x-slot:meta>
</x-page-header>

<div class="card mb-4">
    <div class="card-body d-flex flex-wrap align-items-center gap-2">
        <a class="btn btn-outline-secondary" href="{{ route('staff.reservations', ['ngay' => $day->subDay()->toDateString()]) }}" aria-label="Ngày trước"><i class="bi bi-chevron-left"></i></a>
        <form method="get" action="{{ route('staff.reservations') }}" class="d-flex gap-2">
            <input class="form-control" type="date" name="ngay" value="{{ $day->toDateString() }}" aria-label="Chọn ngày" required>
            <button class="btn btn-outline-primary">Xem</button>
        </form>
        <a class="btn btn-outline-secondary" href="{{ route('staff.reservations', ['ngay' => $day->addDay()->toDateString()]) }}" aria-label="Ngày sau"><i class="bi bi-chevron-right"></i></a>
        @unless($day->isToday())
            <a class="btn btn-link" href="{{ route('staff.reservations') }}">Về hôm nay</a>
        @endunless
        <span class="ms-auto text-muted small"><i class="bi bi-people me-1"></i>Nhận đặt trước tối đa {{ $capacity }} khách mỗi khung giờ</span>
    </div>
</div>

<div class="stat-strip">
    <div class="stat"><span class="stat-label">Lịch trong ngày</span><span class="stat-value">{{ $active->count() }}</span></div>
    <div class="stat"><span class="stat-label">Khách đã xác nhận</span><span class="stat-value">{{ $confirmedGuests }}</span></div>
    <div class="stat"><span class="stat-label">Khách đã đến</span><span class="stat-value">{{ $arrivedGuests }}</span></div>
    <div class="stat {{ $dayPending > 0 ? 'is-alert' : '' }}"><span class="stat-label">Chờ xác nhận trong ngày</span><span class="stat-value">{{ $dayPending }}</span></div>
</div>

<div class="row g-4">
    <div class="col-xl-4">
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0"><i class="bi bi-hourglass-split me-2"></i>Chờ xác nhận</h2>
                <span class="badge text-bg-warning">{{ $pending->count() }}</span>
            </div>
            @if($pending->isEmpty())
                <div class="card-body text-muted small">Không có yêu cầu nào đang chờ.</div>
            @else
                <ul class="list-group list-group-flush">
                    @foreach($pending as $booking)
                        @php
                            $at = \Carbon\Carbon::parse($booking->reserved_at);
                            $taken = $seatsTaken[$booking->id] ?? 0;
                            $fits = $taken + (int) $booking->guests <= $capacity;
                        @endphp
                        <li class="list-group-item">
                            <div class="d-flex justify-content-between align-items-start gap-2">
                                <strong>{{ $at->format('H:i') }} · {{ $weekdays[$at->dayOfWeek] }} {{ $at->format('d/m') }}</strong>
                                <span class="badge bg-light text-body border font-monospace">{{ $booking->code }}</span>
                            </div>
                            <div>{{ $booking->name }} · <a href="{{ \App\Support\Website::telHref($booking->phone) }}">{{ $booking->phone }}</a></div>
                            <div class="small text-muted">{{ $booking->guests }} khách @if(! empty($booking->area_name))· {{ $booking->area_name }}@endif</div>
                            @if(! empty($booking->handled_at))<div class="small text-warning-emphasis"><i class="bi bi-arrow-repeat me-1"></i>Khách đã đổi lịch sau khi quán xác nhận, cần xác nhận lại</div>@endif
                            @if($booking->note)<div class="small"><i class="bi bi-chat-left-text me-1"></i>{{ $booking->note }}</div>@endif
                            <div class="small {{ $fits ? 'text-muted' : 'text-danger fw-semibold' }}"><i class="bi bi-people me-1"></i>Đã xác nhận {{ $taken }}/{{ $capacity }} chỗ quanh giờ này{{ $fits ? '' : ' · không đủ chỗ cho nhóm này' }}</div>
                            <div class="d-flex gap-2 mt-2">
                                <form method="post" action="{{ route('staff.reservations.decide', $booking->id) }}" class="flex-grow-1">
                                    @csrf
                                    <input type="hidden" name="status" value="confirmed">
                                    <button class="btn btn-sm btn-primary w-100" @disabled(! $fits)><i class="bi bi-check2 me-1"></i>Xác nhận</button>
                                </form>
                                <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#pending-reject-{{ $booking->id }}" aria-expanded="false" aria-controls="pending-reject-{{ $booking->id }}"><i class="bi bi-x-lg me-1"></i>Từ chối</button>
                            </div>
                            <form method="post" action="{{ route('staff.reservations.decide', $booking->id) }}" class="collapse mt-2" id="pending-reject-{{ $booking->id }}">
                                @csrf
                                <input type="hidden" name="status" value="rejected">
                                <div class="input-group input-group-sm">
                                    <input class="form-control" name="staff_note" maxlength="255" placeholder="Lý do không nhận (khách sẽ thấy)" aria-label="Lý do không nhận" required>
                                    <button class="btn btn-outline-danger">Gửi</button>
                                </div>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>

    <div class="col-xl-8">
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h2 class="h6 mb-0"><i class="bi bi-calendar-day me-2"></i>Lịch {{ $weekdays[$day->dayOfWeek] }}, {{ $day->format('d/m/Y') }}</h2>
                <span class="small text-muted">{{ $confirmedGuests + $arrivedGuests }} khách đã xác nhận hoặc đã đến</span>
            </div>
            @if($reservations->isEmpty())
                <div class="card-body text-muted small">Chưa có lịch đặt bàn nào trong ngày này.</div>
            @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr><th class="ps-3">Giờ</th><th>Mã</th><th>Khách</th><th class="text-end">Số khách</th><th>Khu vực</th><th>Trạng thái</th><th class="pe-3 text-end">Thao tác</th></tr>
                        </thead>
                        <tbody>
                        @foreach($reservations as $booking)
                            @php
                                $at = \Carbon\Carbon::parse($booking->reserved_at);
                                $taken = $seatsTaken[$booking->id] ?? 0;
                                $fits = $taken + (int) $booking->guests <= $capacity;
                            @endphp
                            <tr>
                                <td class="ps-3 fw-semibold">{{ $at->format('H:i') }}</td>
                                <td class="font-monospace small">{{ $booking->code }}</td>
                                <td>
                                    {{ $booking->name }}
                                    <div class="small"><a href="{{ \App\Support\Website::telHref($booking->phone) }}">{{ $booking->phone }}</a></div>
                                    @if($booking->note)<div class="small text-muted"><i class="bi bi-chat-left-text me-1"></i>{{ $booking->note }}</div>@endif
                                    @if($booking->staff_note)<div class="small text-muted"><i class="bi bi-reply me-1"></i>{{ $booking->staff_note }}</div>@endif
                                </td>
                                <td class="text-end">{{ $booking->guests }}</td>
                                <td>{{ $booking->area_name ?: '—' }}</td>
                                <td>
                                    <span class="badge text-bg-{{ $tones[$booking->status] ?? 'secondary' }}">{{ $statuses[$booking->status] ?? $booking->status }}</span>
                                    @if($booking->status === 'pending' && ! empty($booking->handled_at))<div class="small text-warning-emphasis">Khách đã đổi lịch</div>@endif
                                    @if($booking->status === 'pending')<div class="small {{ $fits ? 'text-muted' : 'text-danger fw-semibold' }}">Đã xác nhận {{ $taken }}/{{ $capacity }} chỗ</div>@endif
                                </td>
                                <td class="pe-3 text-end" style="min-width:220px">
                                    @if(in_array($booking->status,['pending','confirmed']))
                                    <form method="post" action="{{ route('staff.reservations.seat',$booking->id) }}" class="mb-2 text-start">@csrf
                                        <label class="form-label w-100 small">Bàn phục vụ<select class="form-select form-select-sm" name="cafe_table_id" required>
                                            @foreach($tables as $table)<option value="{{ $table->id }}" @selected($booking->cafe_table_id === $table->id) @disabled(($table->capacity ?? 0) < $booking->guests)>{{ $table->name }} · {{ $table->capacity ?? 0 }} chỗ</option>@endforeach
                                        </select></label>
                                        <button class="btn btn-sm btn-outline-primary" name="action" value="assign">Phân bàn</button>
                                        <button class="btn btn-sm btn-success" name="action" value="arrive">Nhận khách & mở bàn</button>
                                    </form>
                                    @elseif($booking->table_session_id)
                                    <a href="{{ route('staff.table',$booking->cafe_table_id) }}" class="btn btn-sm btn-outline-primary">Phiên phục vụ #{{ $booking->table_session_id }}</a>
                                    @endif
                                    @if($booking->status === 'pending')
                                        <div class="d-inline-flex gap-1 flex-wrap justify-content-end">
                                            <form method="post" action="{{ route('staff.reservations.decide', $booking->id) }}">
                                                @csrf
                                                <input type="hidden" name="status" value="confirmed">
                                                <button class="btn btn-sm btn-primary" @disabled(! $fits)><i class="bi bi-check2 me-1"></i>Xác nhận</button>
                                            </form>
                                            <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#day-reject-{{ $booking->id }}" aria-expanded="false" aria-controls="day-reject-{{ $booking->id }}">Từ chối</button>
                                        </div>
                                    @elseif($booking->status === 'confirmed')
                                        <div class="d-inline-flex gap-1 flex-wrap justify-content-end">
                                            @if($at->isToday() && $booking->cafe_table_id)
                                            <form method="post" action="{{ route('staff.reservations.decide', $booking->id) }}">
                                                @csrf
                                                <input type="hidden" name="status" value="arrived">
                                                <button class="btn btn-sm btn-success"><i class="bi bi-person-check me-1"></i>Khách đã đến</button>
                                            </form>
                                            @endif
                                            @if($at->isPast())
                                            <form method="post" action="{{ route('staff.reservations.decide', $booking->id) }}">
                                                @csrf
                                                <input type="hidden" name="status" value="no_show">
                                                <button class="btn btn-sm btn-outline-dark">Không đến</button>
                                            </form>
                                            @endif
                                            <button class="btn btn-sm btn-outline-danger" type="button" data-bs-toggle="collapse" data-bs-target="#day-reject-{{ $booking->id }}" aria-expanded="false" aria-controls="day-reject-{{ $booking->id }}">Hủy lịch</button>
                                        </div>
                                    @else
                                        <span class="text-muted small">—</span>
                                    @endif
                                    @if(in_array($booking->status, ['pending', 'confirmed'], true))
                                        <form method="post" action="{{ route('staff.reservations.decide', $booking->id) }}" class="collapse mt-2" id="day-reject-{{ $booking->id }}">
                                            @csrf
                                            <input type="hidden" name="status" value="rejected">
                                            <div class="input-group input-group-sm">
                                                <input class="form-control" name="staff_note" maxlength="255" placeholder="{{ $booking->status === 'confirmed' ? 'Lý do hủy lịch' : 'Lý do không nhận' }} (khách sẽ thấy)" aria-label="Lý do" required>
                                                <button class="btn btn-outline-danger">Gửi</button>
                                            </div>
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
@endsection
