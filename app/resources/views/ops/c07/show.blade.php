@extends('layouts.metis')
@section('title', 'Đặt bàn '.$reservation->code.' · '.$shop['shop_name'])
@section('topbar', 'Chi tiết đặt bàn '.$reservation->code)

@section('content')
@php
    $at = \Carbon\CarbonImmutable::parse((string) $reservation->reserved_at);
    $isOpen = in_array($reservation->status, ['pending', 'confirmed'], true);
@endphp

<x-page-header
    title="Đặt bàn {{ $reservation->code }}"
    subtitle="{{ $reservation->name }} · {{ $reservation->phone }} · {{ $reservation->guests }} khách lúc {{ $at->format('H:i d/m/Y') }}"
    :back="['url' => route('c07.index'), 'label' => 'Quay lại lịch đặt bàn']"
>
    <span class="badge text-bg-primary">{{ $reservation->status_label }}</span>
</x-page-header>

<div class="row g-4">
    <div class="col-lg-6">
        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0">Thông tin đặt bàn &amp; Sức chứa khung giờ</h2></div>
            <div class="card-body">
                <dl class="row mb-0 small">
                    <dt class="col-sm-4">Mã đặt bàn</dt>
                    <dd class="col-sm-8 font-monospace">{{ $reservation->code }}</dd>
                    <dt class="col-sm-4">Khách hàng</dt>
                    <dd class="col-sm-8">{{ $reservation->name }} · {{ $reservation->phone }}</dd>
                    <dt class="col-sm-4">Thời gian hẹn</dt>
                    <dd class="col-sm-8">{{ $at->format('H:i d/m/Y') }}</dd>
                    <dt class="col-sm-4">Số khách</dt>
                    <dd class="col-sm-8">{{ $reservation->guests }} khách</dd>
                    <dt class="col-sm-4">Khu vực</dt>
                    <dd class="col-sm-8">{{ $reservation->area_name ?: 'Bất kỳ' }}</dd>
                    <dt class="col-sm-4">Bàn đã xếp</dt>
                    <dd class="col-sm-8">{{ $reservation->table_names !== [] ? implode(' + ', $reservation->table_names) : 'Chưa xếp bàn' }}</dd>
                    <dt class="col-sm-4">Phiên bàn</dt>
                    <dd class="col-sm-8">{{ $reservation->table_session_id ? '#'.$reservation->table_session_id : 'Chưa mở' }}</dd>
                    <dt class="col-sm-4">Ghi chú khách</dt>
                    <dd class="col-sm-8">{{ $reservation->note ?: 'Không có' }}</dd>
                    <dt class="col-sm-4">Ghi chú nhân viên</dt>
                    <dd class="col-sm-8">{{ $reservation->staff_note ?: 'Không có' }}</dd>
                </dl>
                <hr>
                <div class="small text-muted">
                    Toàn quán đang giữ <strong>{{ $capacityOverview['used_seats'] }}/{{ $capacityOverview['total_capacity'] }}</strong> chỗ
                    trong cửa sổ {{ $capacityOverview['window_minutes'] }} phút quanh giờ hẹn.
                </div>
            </div>
        </div>

        @if($isOpen)
            <div class="card mb-4">
                <div class="card-header"><h2 class="h6 mb-0">Phân bổ bàn (1 hoặc nhiều bàn) &amp; Check-in</h2></div>
                <div class="card-body">
                    <form method="post" action="{{ route('c07.tables', $reservation->id) }}" class="mb-3">
                        @csrf
                        <div class="mb-2 small fw-semibold">Chọn bàn phục vụ (có thể chọn nhiều bàn ghép):</div>
                        <div class="row g-2 mb-3">
                            @forelse($tables as $table)
                                <div class="col-6">
                                    <label class="form-check small">
                                        <input class="form-check-input" type="checkbox" name="table_ids[]" value="{{ $table->id }}"
                                            @checked(in_array((int) $table->id, $reservation->table_ids, true))>
                                        <span class="form-check-label">{{ $table->name }} ({{ $table->capacity ?? 0 }} chỗ · {{ $table->area_name ?: 'Chung' }})</span>
                                    </label>
                                </div>
                            @empty
                                <div class="col-12 text-muted small">Chưa có dữ liệu bàn khả dụng.</div>
                            @endforelse
                        </div>
                        @if($canDecide)
                            <button class="btn btn-sm btn-outline-primary" type="submit">Lưu phân bổ bàn</button>
                        @endif
                    </form>

                    <form method="post" action="{{ route('c07.check-in', $reservation->id) }}" class="border-top pt-3">
                        @csrf
                        <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                        @foreach($reservation->table_ids as $tid)
                            <input type="hidden" name="table_ids[]" value="{{ $tid }}">
                        @endforeach
                        <button class="btn btn-sm btn-success" type="submit" @disabled($reservation->table_ids === [])>
                            <i class="bi bi-person-check me-1"></i>Khách đã đến (Check-in &amp; mở phiên)
                        </button>
                        @if($reservation->table_ids === [])
                            <span class="small text-muted ms-2">Hãy phân bổ bàn trước khi check-in.</span>
                        @endif
                    </form>
                </div>
            </div>
        @endif

        @if($canDecide && $isOpen)
            <div class="card mb-4">
                <div class="card-header"><h2 class="h6 mb-0">Xác nhận / Từ chối / Đổi giờ / Hủy</h2></div>
                <div class="card-body d-flex flex-column gap-3">
                    @if($reservation->status === 'pending')
                        <form method="post" action="{{ route('c07.confirm', $reservation->id) }}">
                            @csrf
                            <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                            <button class="btn btn-sm btn-primary" type="submit">Xác nhận đặt bàn</button>
                        </form>
                    @endif

                    <form method="post" action="{{ route('c07.reschedule', $reservation->id) }}" class="row g-2 border-top pt-3">
                        @csrf
                        <div class="col-12 fw-semibold small">Thay đổi thời gian đặt</div>
                        <div class="col-md-5">
                            <input class="form-control form-control-sm" type="datetime-local" name="reserved_at" value="{{ $at->format('Y-m-d\TH:i') }}" required>
                        </div>
                        <div class="col-md-3">
                            <input class="form-control form-control-sm" type="number" name="guests" min="1" max="100" value="{{ $reservation->guests }}" required>
                        </div>
                        <div class="col-md-4">
                            <select class="form-select form-select-sm" name="area_id">
                                <option value="">Bất kỳ</option>
                                @foreach($areas as $area)
                                    <option value="{{ $area->id }}" @selected((int) $reservation->area_id === (int) $area->id)>{{ $area->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-8">
                            <input class="form-control form-control-sm" name="reason" maxlength="255" placeholder="Lý do đổi giờ">
                        </div>
                        <div class="col-md-4">
                            <button class="btn btn-sm btn-outline-primary w-100" type="submit">Cập nhật giờ</button>
                        </div>
                    </form>

                    @if($reservation->status === 'confirmed')
                        <form method="post" action="{{ route('c07.no-show', $reservation->id) }}" class="border-top pt-3 d-flex gap-2">
                            @csrf
                            <input class="form-control form-control-sm" name="reason" maxlength="255" placeholder="Ghi chú no-show">
                            <button class="btn btn-sm btn-dark" type="submit">Khách không đến</button>
                        </form>
                    @endif

                    <form method="post" action="{{ route('c07.reject', $reservation->id) }}" class="border-top pt-3 d-flex gap-2">
                        @csrf
                        <input class="form-control form-control-sm" name="staff_note" maxlength="255" placeholder="Lý do từ chối" required>
                        <button class="btn btn-sm btn-outline-danger" type="submit">Từ chối</button>
                    </form>

                    <form method="post" action="{{ route('c07.cancel', $reservation->id) }}" class="border-top pt-3 row g-2">
                        @csrf
                        <div class="col-md-6">
                            <input class="form-control form-control-sm" name="reason" maxlength="255" placeholder="Lý do hủy lịch" required>
                        </div>
                        <div class="col-md-3">
                            <select class="form-select form-select-sm" name="deposit_action">
                                <option value="keep">Giữ trạng thái cọc</option>
                                <option value="forfeit">Thu giữ cọc</option>
                                @if($canRefundDeposit)
                                    <option value="refund">Hoàn cọc</option>
                                @endif
                            </select>
                        </div>
                        <div class="col-md-3">
                            <button class="btn btn-sm btn-danger w-100" type="submit">Hủy đặt bàn</button>
                        </div>
                    </form>
                </div>
            </div>
        @endif
    </div>

    <div class="col-lg-6">
        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0">Quản lý tiền đặt cọc</h2></div>
            <div class="card-body">
                <div class="d-flex justify-content-between mb-3">
                    <span>Cọc yêu cầu: <strong>{{ number_format((int) $reservation->deposit_required, 0, ',', '.') }} ₫</strong></span>
                    <span>Đã thu: <strong>{{ number_format((int) $reservation->deposit_paid, 0, ',', '.') }} ₫</strong></span>
                </div>

                @if($canDecide && $isOpen)
                    <form method="post" action="{{ route('c07.deposit.collect', $reservation->id) }}" class="row g-2 mb-3">
                        @csrf
                        <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                        <div class="col-md-4">
                            <input class="form-control form-control-sm" type="number" name="amount" min="1" placeholder="Số tiền thu" required>
                        </div>
                        <div class="col-md-4">
                            <select class="form-select form-select-sm" name="method">
                                <option value="cash">Tiền mặt</option>
                                <option value="transfer">Chuyển khoản</option>
                                <option value="card">Thẻ</option>
                                <option value="ewallet">Ví điện tử</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <input class="form-control form-control-sm" name="reference" maxlength="80" placeholder="Mã tham chiếu (nếu CK)">
                        </div>
                        <div class="col-12">
                            <button class="btn btn-sm btn-primary" type="submit">Thu tiền cọc</button>
                        </div>
                    </form>
                @endif

                @if($canRefundDeposit && (int) $reservation->deposit_paid > 0 && $reservation->status !== 'arrived')
                    <form method="post" action="{{ route('c07.deposit.refund', $reservation->id) }}" class="row g-2 border-top pt-3 mb-3">
                        @csrf
                        <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                        <div class="col-md-3">
                            <input class="form-control form-control-sm" type="number" name="amount" min="1" max="{{ (int) $reservation->deposit_paid }}" value="{{ (int) $reservation->deposit_paid }}" required>
                        </div>
                        <div class="col-md-3">
                            <select class="form-select form-select-sm" name="method">
                                <option value="cash">Tiền mặt</option>
                                <option value="transfer">Chuyển khoản</option>
                                <option value="ewallet">Ví điện tử</option>
                                <option value="card">Thẻ</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <input class="form-control form-control-sm" name="reason" maxlength="255" placeholder="Lý do hoàn cọc" required>
                        </div>
                        <div class="col-12">
                            <button class="btn btn-sm btn-outline-danger" type="submit">Hoàn tiền cọc</button>
                        </div>
                    </form>
                @endif

                <h3 class="h6 border-top pt-3">Lịch sử giao dịch cọc</h3>
                @if($depositLedger === [])
                    <div class="small text-muted">Chưa có dữ liệu giao dịch cọc.</div>
                @else
                    <ul class="list-group list-group-flush small">
                        @foreach($depositLedger as $entry)
                            <li class="list-group-item px-0 d-flex justify-content-between">
                                <span>{{ $entry['kind'] ?? '' }} ({{ $entry['method'] ?? ($entry['fund'] ?? '—') }}) @if(!empty($entry['reason']))· {{ $entry['reason'] }}@endif</span>
                                <strong>{{ number_format((int) ($entry['amount'] ?? 0), 0, ',', '.') }} ₫</strong>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0">Lịch sử đổi thời gian đặt</h2></div>
            <div class="card-body">
                @if($rescheduleHistory === [])
                    <div class="small text-muted">Chưa có dữ liệu thay đổi lịch.</div>
                @else
                    <ul class="list-group list-group-flush small">
                        @foreach($rescheduleHistory as $item)
                            <li class="list-group-item px-0">
                                <div>Từ <strong>{{ \App\Support\VnDate::show($item['reserved_at'] ?? null, '') }}</strong> sang <strong>{{ \App\Support\VnDate::show($item['to_reserved_at'] ?? null, '') }}</strong></div>
                                <div class="text-muted">Lý do: {{ $item['reason'] ?? '—' }} · {{ \App\Support\VnDate::show($item['changed_at'] ?? null, '') }}</div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
