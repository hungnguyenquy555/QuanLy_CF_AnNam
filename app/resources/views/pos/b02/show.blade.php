@extends('layouts.metis')
@section('title', $table->name.' · Bàn & Khu vực')
@section('topbar', 'Chi tiết bàn · '.$table->name)

@section('content')
@php
    $canOperate = \App\Domains\Shared\RbacService::hasAnyRole(['owner', 'manager', 'cashier', 'waiter']);
    $canCashier = \App\Domains\Shared\RbacService::hasAnyRole(['owner', 'manager', 'cashier']);
    $canManager = \App\Domains\Shared\RbacService::hasAnyRole(['owner', 'manager']);
    $partyLabel = $joinedTables->pluck('name')->prepend($table->name)->implode(' + ');
    $statusLabel = match (true) {
        $table->locked_at !== null => ['Khóa bảo trì', 'bg-danger-subtle text-danger-emphasis'],
        ! (bool) $table->active => ['Ngưng sử dụng', 'bg-secondary-subtle text-secondary-emphasis'],
        $joinedToHost !== null => ['Đang ghép vào '.$joinedToHost->name, 'bg-info-subtle text-info-emphasis'],
        (bool) $session => ['Đang phục vụ', 'bg-warning-subtle text-warning-emphasis'],
        default => ['Trống', 'bg-success-subtle text-success-emphasis'],
    };
@endphp

<x-page-header :title="$partyLabel" subtitle="{{ ($table->area_name ?: 'Chưa xếp khu vực') }}@if($table->floor) · {{ $table->floor }}@endif · {{ $table->capacity ? $table->capacity.' ghế' : 'Chưa đặt số ghế' }}" :back="['url' => route('b02.index'), 'label' => 'Sơ đồ bàn']">
    <x-slot:meta>
        <span class="badge {{ $statusLabel[1] }}">{{ $statusLabel[0] }}</span>
    </x-slot:meta>
    <a class="btn btn-outline-secondary" href="{{ route('b02.tables.history', $table->id) }}">
        <i class="bi bi-clock-history me-1"></i> Lịch sử phục vụ
    </a>
    @if($canCashier)
        <a class="btn btn-outline-secondary" href="{{ route('b02.tables.qr.print', $table->id) }}" target="_blank">
            <i class="bi bi-qr-code me-1"></i> In mã QR
        </a>
    @endif
</x-page-header>

@if($joinedToHost)
    <div class="alert alert-info d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span><i class="bi bi-link-45deg me-1"></i>Bàn này đang ghép chung hóa đơn với <strong>{{ $joinedToHost->name }}</strong>.</span>
        <div class="d-flex gap-2">
            <a class="btn btn-sm btn-outline-primary" href="{{ route('b02.tables.show', $joinedToHost->id) }}">Xem bàn chính</a>
            @if($canOperate)
                <form method="post" action="{{ route('b02.tables.unjoin', $table->id) }}">
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <button type="submit" class="btn btn-sm btn-outline-danger">Tách khỏi nhóm</button>
                </form>
            @endif
        </div>
    </div>
@endif

@if($table->locked_at)
    <div class="alert alert-danger d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span><i class="bi bi-lock-fill me-1"></i>Bàn đang khóa: <strong>{{ $table->lock_reason }}</strong> (từ {{ \Carbon\Carbon::parse($table->locked_at)->format('d/m H:i') }})</span>
        @if($canCashier)
            <form method="post" action="{{ route('b02.tables.unlock', $table->id) }}">
                @csrf
                <button type="submit" class="btn btn-sm btn-light">Mở khóa bàn</button>
            </form>
        @endif
    </div>
@endif

<div class="row g-4">
    {{-- Cột trái: Phiên hiện tại & Hóa đơn hiện tại (B02.16, B02.21) --}}
    <div class="col-lg-7">
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0"><i class="bi bi-receipt me-2"></i>Phiên & hóa đơn hiện tại</h2>
                @if($session)
                    <span class="badge bg-warning-subtle text-warning-emphasis">
                        <i class="bi bi-clock me-1"></i>Đã dùng {{ $usingDurationLabel }}
                    </span>
                @endif
            </div>
            <div class="card-body">
                @if(! $session)
                    <p class="text-muted mb-3">Chưa có dữ liệu phiên đang mở cho bàn này.</p>
                    @if($canOperate && $table->active && $table->locked_at === null && $joinedToHost === null)
                        <form method="post" action="{{ route('b02.tables.open', $table->id) }}" class="row g-2 align-items-end">
                            @csrf
                            <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                            <div class="col-sm-4">
                                <label class="form-label small" for="guests-count">Số khách</label>
                                <input class="form-control form-control-sm" id="guests-count" name="guests_count" type="number" min="1" max="100" value="1">
                            </div>
                            <div class="col-sm-8">
                                <button type="submit" class="btn btn-sm btn-success"><i class="bi bi-play-fill me-1"></i>Mở phiên phục vụ</button>
                            </div>
                        </form>
                    @endif
                @else
                    <div class="row g-2 small mb-3">
                        <div class="col-sm-6">Mã đơn: <strong>{{ $order->order_code ?? '#'.$order->id }}</strong></div>
                        <div class="col-sm-6">Số khách: <strong>{{ $session->guests_count ?? 1 }}</strong></div>
                        <div class="col-sm-6">Mở lúc: <strong>{{ \Carbon\Carbon::parse($session->created_at)->format('d/m/Y H:i') }}</strong></div>
                        <div class="col-sm-6">Thời gian sử dụng: <strong>{{ $usingDurationLabel }}</strong></div>
                    </div>

                    @if($joinedTables->isNotEmpty())
                        <div class="mb-3">
                            <span class="small fw-semibold me-2">Bàn đang ghép:</span>
                            @foreach($joinedTables as $jt)
                                <span class="badge bg-light text-dark border me-1">
                                    {{ $jt->name }}
                                    @if($canOperate)
                                        <form method="post" action="{{ route('b02.tables.unjoin', $jt->id) }}" class="d-inline">
                                            @csrf
                                            <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                            <button type="submit" class="btn btn-link btn-sm p-0 ms-1 text-danger text-decoration-none" title="Tách {{ $jt->name }}">&times;</button>
                                        </form>
                                    @endif
                                </span>
                            @endforeach
                        </div>
                    @endif

                    @if($splittableItems->isEmpty())
                        <p class="text-muted small">Chưa có dữ liệu món đã xác nhận trong hóa đơn.</p>
                    @else
                        <div class="table-responsive mb-3">
                            <table class="table table-sm align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Món</th>
                                        <th class="text-center">SL</th>
                                        <th class="text-end">Thành tiền</th>
                                        <th>Trạng thái</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($splittableItems as $item)
                                        <tr>
                                            <td>{{ $item->name_snapshot }}@if($item->size_name_snapshot) ({{ $item->size_name_snapshot }})@endif</td>
                                            <td class="text-center">{{ $item->quantity }}</td>
                                            <td class="text-end">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $item->line_total) }}</td>
                                            <td><span class="badge bg-light text-dark border">{{ ['pending' => 'Chờ pha', 'preparing' => 'Đang pha', 'ready' => 'Pha xong', 'served' => 'Đã giao', 'cancelled' => 'Đã hủy'][$item->status] ?? $item->status }}</span></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif

                    @if($summary)
                        <div class="border rounded p-3 bg-light-subtle small">
                            <div class="d-flex justify-content-between"><span>Tạm tính</span><strong>{{ \App\Domains\Shared\MoneyService::formatVnd($summary['subtotal']) }}</strong></div>
                            <div class="d-flex justify-content-between"><span>Giảm giá</span><span>-{{ \App\Domains\Shared\MoneyService::formatVnd($summary['discount']) }}</span></div>
                            <div class="d-flex justify-content-between"><span>Phụ phí & thuế</span><span>{{ \App\Domains\Shared\MoneyService::formatVnd($summary['surcharge'] + $summary['tax']) }}</span></div>
                            <hr class="my-2">
                            <div class="d-flex justify-content-between"><span>Tổng phải trả</span><strong>{{ \App\Domains\Shared\MoneyService::formatVnd($summary['payable']) }}</strong></div>
                            <div class="d-flex justify-content-between"><span>Đã thanh toán ròng</span><strong class="text-success">{{ \App\Domains\Shared\MoneyService::formatVnd($summary['net_paid']) }}</strong></div>
                            <div class="d-flex justify-content-between"><span>Còn phải trả</span><strong class="{{ $summary['outstanding'] > 0 ? 'text-danger' : 'text-success' }}">{{ \App\Domains\Shared\MoneyService::formatVnd($summary['outstanding']) }}</strong></div>
                        </div>
                    @endif

                    @if($canCashier)
                        <hr>
                        <form method="post" action="{{ route('b02.tables.close', $table->id) }}" class="d-flex flex-wrap gap-2 align-items-center">
                            @csrf
                            <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                            <button type="submit" class="btn btn-danger btn-sm">
                                <i class="bi bi-door-closed me-1"></i> Đóng phiên & giải phóng bàn
                            </button>
                            @if($canManager && $summary && $summary['outstanding'] > 0)
                                <input type="hidden" name="approved_exception" value="1">
                                <input type="text" name="exception_reason" class="form-control form-control-sm w-auto" placeholder="Lý do duyệt nợ (chủ/quản lý)">
                            @endif
                        </form>
                    @endif
                @endif
            </div>
        </div>

        {{-- Lịch sử gần đây (B02.22) --}}
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0"><i class="bi bi-clock-history me-2"></i>Lịch sử phục vụ gần đây</h2>
                <a class="small text-decoration-none" href="{{ route('b02.tables.history', $table->id) }}">Xem tất cả</a>
            </div>
            <div class="card-body">
                @if($recentSessions->isEmpty())
                    <p class="text-muted mb-0">Chưa có dữ liệu</p>
                @else
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead><tr><th>Phiên</th><th>Thời gian</th><th>Tổng</th><th>Trạng thái</th></tr></thead>
                            <tbody>
                                @foreach($recentSessions as $rs)
                                    <tr>
                                        <td>#{{ $rs->id }} ({{ $rs->order_code ?: '—' }})</td>
                                        <td>{{ \Carbon\Carbon::parse($rs->created_at)->format('d/m H:i') }} · {{ $rs->duration_label }}</td>
                                        <td>{{ $rs->money ? \App\Domains\Shared\MoneyService::formatVnd($rs->money['payable']) : '0 ₫' }}</td>
                                        <td><span class="badge bg-light text-dark border">{{ ['open' => 'Đang ngồi', 'closed' => 'Đã đóng'][$rs->status] ?? $rs->status }}</span></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>
    </div>

    {{-- Cột phải: Chuyển bàn, Ghép/Gộp bàn, Tách bàn, Khóa bàn, Đặt bàn (B02.12..B02.15, B02.20) --}}
    <div class="col-lg-5">
        @if($session && $canOperate)
            {{-- B02.12 Chuyển bàn --}}
            <div class="card mb-3">
                <div class="card-header"><h3 class="h6 mb-0"><i class="bi bi-arrow-right-square me-2"></i>Chuyển bàn</h3></div>
                <div class="card-body">
                    @if($freeTables->isEmpty())
                        <p class="text-muted small mb-0">Chưa có dữ liệu bàn trống phù hợp.</p>
                    @else
                        <form method="post" action="{{ route('b02.tables.transfer', $table->id) }}" class="d-flex gap-2">
                            @csrf
                            <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                            <select class="form-select form-select-sm" name="target_table_id" required>
                                @foreach($freeTables as $ft)
                                    <option value="{{ $ft->id }}">{{ $ft->name }} ({{ $ft->area_name ?: 'Chung' }})</option>
                                @endforeach
                            </select>
                            <button type="submit" class="btn btn-sm btn-outline-primary text-nowrap">Chuyển</button>
                        </form>
                    @endif
                </div>
            </div>

            {{-- B02.13 Ghép bàn trống & Gộp bàn đang phục vụ --}}
            <div class="card mb-3">
                <div class="card-header"><h3 class="h6 mb-0"><i class="bi bi-link-45deg me-2"></i>Ghép / gộp bàn</h3></div>
                <div class="card-body">
                    @if($freeTables->isNotEmpty())
                        <form method="post" action="{{ route('b02.tables.join', $table->id) }}" class="mb-3">
                            @csrf
                            <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                            <label class="form-label small">Ghép bàn trống vào {{ $table->name }}</label>
                            <div class="d-flex gap-2">
                                <select class="form-select form-select-sm" name="table_ids[]" multiple size="3" required>
                                    @foreach($freeTables as $ft)
                                        <option value="{{ $ft->id }}">{{ $ft->name }}</option>
                                    @endforeach
                                </select>
                                <button type="submit" class="btn btn-sm btn-outline-secondary text-nowrap align-self-start">Ghép</button>
                            </div>
                        </form>
                    @endif

                    @if($canCashier && $servingTables->isNotEmpty())
                        <form method="post" action="{{ route('b02.tables.merge', $table->id) }}" class="pt-2 border-top">
                            @csrf
                            <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                            <label class="form-label small">Gộp vào bàn đang phục vụ</label>
                            <div class="d-flex gap-2">
                                <select class="form-select form-select-sm" name="target_table_id" required>
                                    @foreach($servingTables as $st)
                                        <option value="{{ $st->id }}">{{ $st->name }}</option>
                                    @endforeach
                                </select>
                                <button type="submit" class="btn btn-sm btn-outline-warning text-nowrap">Gộp</button>
                            </div>
                        </form>
                    @endif

                    @if($freeTables->isEmpty() && $servingTables->isEmpty())
                        <p class="text-muted small mb-0">Chưa có dữ liệu bàn phù hợp để ghép/gộp.</p>
                    @endif
                </div>
            </div>

            {{-- B02.14 Tách món sang bàn trống --}}
            @if($canCashier && $splittableItems->isNotEmpty() && $freeTables->isNotEmpty())
                <div class="card mb-3">
                    <div class="card-header"><h3 class="h6 mb-0"><i class="bi bi-scissors me-2"></i>Tách món sang bàn mới</h3></div>
                    <div class="card-body">
                        <form method="post" action="{{ route('b02.tables.split', $table->id) }}">
                            @csrf
                            <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                            <div class="mb-2">
                                <label class="form-label small">Bàn đích</label>
                                <select class="form-select form-select-sm" name="target_table_id" required>
                                    @foreach($freeTables as $ft)
                                        <option value="{{ $ft->id }}">{{ $ft->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="mb-2 small">
                                @foreach($splittableItems as $idx => $item)
                                    <div class="form-check d-flex justify-content-between align-items-center mb-1">
                                        <div>
                                            <input class="form-check-input" type="checkbox" name="items[{{ $idx }}][order_item_id]" value="{{ $item->id }}" id="split-{{ $item->id }}">
                                            <label class="form-check-label" for="split-{{ $item->id }}">{{ $item->name_snapshot }} (tối đa {{ $item->quantity }})</label>
                                        </div>
                                        <input type="number" class="form-control form-control-sm" style="width:4.5rem" name="items[{{ $idx }}][quantity]" min="1" max="{{ $item->quantity }}" value="{{ $item->quantity }}">
                                    </div>
                                @endforeach
                            </div>
                            <button type="submit" class="btn btn-sm btn-outline-primary w-100">Tách bàn</button>
                        </form>
                    </div>
                </div>
            @endif
        @endif

        {{-- B02.15 Khóa bàn tạm thời --}}
        @if(! $session && ! $joinedToHost && $table->locked_at === null && $canCashier)
            <div class="card mb-3">
                <div class="card-header"><h3 class="h6 mb-0"><i class="bi bi-lock me-2"></i>Khóa bàn tạm thời</h3></div>
                <div class="card-body">
                    <form method="post" action="{{ route('b02.tables.lock', $table->id) }}" class="d-flex gap-2">
                        @csrf
                        <input class="form-control form-control-sm" name="lock_reason" maxlength="255" required placeholder="Lý do bảo trì / sửa chữa...">
                        <button type="submit" class="btn btn-sm btn-outline-danger text-nowrap">Khóa bàn</button>
                    </form>
                </div>
            </div>
        @endif

        {{-- B02.20 Đặt bàn gắn với bàn --}}
        <div class="card">
            <div class="card-header"><h3 class="h6 mb-0"><i class="bi bi-calendar-check me-2"></i>Đặt trước của bàn</h3></div>
            <div class="card-body">
                @if($tableReservations->isEmpty())
                    <p class="text-muted small mb-0">Chưa có dữ liệu</p>
                @else
                    @foreach($tableReservations as $res)
                        <div class="border rounded p-2 mb-2 small">
                            <div class="fw-semibold">{{ $res->code }} · {{ $res->name }}</div>
                            <div class="text-muted">{{ \Carbon\Carbon::parse($res->reserved_at)->format('d/m H:i') }} · {{ $res->guests }} khách</div>
                        </div>
                    @endforeach
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
