@extends('layouts.metis')
@section('title', 'Giao hàng #'.$delivery->id.' · '.$shop['shop_name'])
@section('topbar', 'Chi tiết giao hàng #'.$delivery->id)

@php
    $money = fn (int $amount): string => \App\Domains\Shared\MoneyService::formatVnd($amount);
    $itemLabels = ['pending' => 'Chờ pha', 'preparing' => 'Đang pha', 'ready' => 'Pha xong', 'served' => 'Đã giao', 'cancelled' => 'Đã hủy'];
    $isPrepared = $delivery->items->whereNotIn('status', ['ready', 'served', 'cancelled'])->isEmpty();
    $hasCourier = $delivery->assigned_to || ! empty($delivery->meta['provider_name']);
    $nextStep = match (true) {
        $delivery->status === 'waiting' && ! $isPrepared => 'Chờ pha chế làm xong món. Trong lúc chờ có thể chọn người giao trước.',
        $delivery->status === 'waiting' && ! $hasCourier => 'Món đã pha xong. Chọn người giao rồi bấm Lưu phân công.',
        $delivery->status === 'waiting' => 'Người giao lấy món rời quán thì bấm Bắt đầu xuất giao.',
        $delivery->status === 'dispatched' => 'Khách nhận hàng thì nhập số tiền đã thu và bấm Xác nhận đã giao. Không giao được thì ghi lý do rồi bấm Báo giao thất bại.',
        $delivery->status === 'failed' => 'Liên hệ lại khách rồi bấm Giao lại, hoặc bấm Xử lý đơn trả lại để đưa đơn về quán.',
        $delivery->status === 'delivered' && $delivery->cod_received > 0 && ! $delivery->reconciled_at => 'Người giao nộp tiền về quầy: đếm đủ rồi bấm Nhận tiền vào ca đang mở.',
        $delivery->status === 'delivered' => 'Đơn giao này đã xong, không còn việc gì.',
        default => null,
    };
@endphp

@section('content')
<x-page-header
    title="Giao hàng #{{ $delivery->id }} · Đơn {{ $delivery->order_code ?? ('#'.$delivery->order_id) }}"
    subtitle="Khu vực: {{ $delivery->zone_name }} · Trạng thái giao: {{ $delivery->status_label }}"
    :back="['url' => route('c08.index'), 'label' => 'Danh sách giao hàng']">
</x-page-header>

@if($nextStep)
    <div class="alert alert-info" role="status"><strong>Việc tiếp theo:</strong> {{ $nextStep }}</div>
@endif

<div class="row g-4 mb-4">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header fw-semibold">Người nhận và người giao</div>
            <div class="card-body">
                <dl class="row mb-0 small">
                    <dt class="col-sm-4">Người nhận</dt>
                    <dd class="col-sm-8 fw-semibold">{{ $delivery->recipient }}</dd>
                    <dt class="col-sm-4">Số điện thoại</dt>
                    <dd class="col-sm-8">{{ $delivery->phone }}</dd>
                    <dt class="col-sm-4">Địa chỉ</dt>
                    <dd class="col-sm-8">{{ $delivery->address }}</dd>
                    <dt class="col-sm-4">Người giao của quán</dt>
                    <dd class="col-sm-8">{{ $delivery->courier_name ?: 'Chưa phân công' }}</dd>
                    <dt class="col-sm-4">Đơn vị giao ngoài</dt>
                    <dd class="col-sm-8">
                        {{ $delivery->meta['provider_name'] ?? 'Không dùng' }}
                        @if(!empty($delivery->meta['tracking_code']))
                            · Mã vận đơn: <code>{{ $delivery->meta['tracking_code'] }}</code>
                        @endif
                    </dd>
                    <dt class="col-sm-4">Xuất giao lúc</dt>
                    <dd class="col-sm-8">{{ \App\Support\VnDate::show($delivery->dispatched_at, 'Chưa xuất giao') }}</dd>
                    <dt class="col-sm-4">Hoàn tất giao</dt>
                    <dd class="col-sm-8">{{ \App\Support\VnDate::show($delivery->delivered_at, 'Chưa giao') }}</dd>
                    @if($delivery->failure_reason)
                        <dt class="col-sm-4 text-danger">Lý do thất bại/trả</dt>
                        <dd class="col-sm-8 text-danger">{{ $delivery->failure_reason }}</dd>
                    @endif
                </dl>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header fw-semibold">Món và tiền</div>
            <div class="card-body small">
                <div class="d-flex flex-wrap gap-2 mb-3">
                    <span class="badge bg-info-subtle text-info-emphasis">Pha chế: {{ $delivery->prep_status['label'] }}</span>
                    <span class="badge bg-secondary-subtle text-secondary-emphasis">Giao nhận: {{ $delivery->status_label }}</span>
                    <span class="badge bg-light text-dark border">Thanh toán: {{ $delivery->payment_summary['status_label'] }}</span>
                </div>
                <table class="table table-sm mb-2">
                    <thead><tr><th>Món</th><th class="text-end">SL</th><th class="text-end">Thành tiền</th><th>Trạng thái pha</th></tr></thead>
                    <tbody>
                    @forelse($delivery->items as $item)
                        <tr>
                            <td>{{ $item->name_snapshot }} @if($item->size_name_snapshot)({{ $item->size_name_snapshot }})@endif</td>
                            <td class="text-end">{{ $item->quantity }}</td>
                            <td class="text-end">{{ $money((int) $item->line_total) }}</td>
                            <td><span class="badge bg-light text-dark border">{{ $itemLabels[$item->status] ?? $item->status }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="text-muted">Chưa có dữ liệu món.</td></tr>
                    @endforelse
                    </tbody>
                </table>
                <div class="d-flex justify-content-between"><span>Tiền món:</span><strong>{{ $money($delivery->payment_summary['subtotal']) }}</strong></div>
                <div class="d-flex justify-content-between"><span>Phí giao hàng:</span><strong>{{ $money($delivery->delivery_fee) }}</strong></div>
                <div class="d-flex justify-content-between"><span>Tổng phải trả:</span><strong>{{ $money($delivery->payment_summary['payable']) }}</strong></div>
                <div class="d-flex justify-content-between"><span>Đã trả:</span><strong>{{ $money($delivery->payment_summary['net_paid']) }}</strong></div>
                <div class="d-flex justify-content-between text-primary"><span>Người giao còn phải thu:</span><strong>{{ $money($delivery->payment_summary['outstanding']) }}</strong></div>
            </div>
        </div>
    </div>
</div>

<div class="row g-4">
    @if($isCoordinator && in_array($delivery->status, ['waiting', 'failed'], true))
        <div class="col-md-6">
            <div class="card">
                <div class="card-header fw-semibold">Chọn người giao</div>
                <div class="card-body">
                    <form method="post" action="{{ route('c08.assign', $delivery->id) }}" class="row g-2">
                        @csrf
                        <div class="col-12">
                            <label class="form-label small" for="assign-user">Nhân viên của quán</label>
                            <select class="form-select form-select-sm" id="assign-user" name="assigned_to">
                                <option value="">Chưa chọn</option>
                                @foreach($couriers as $c)
                                    <option value="{{ $c->id }}" @selected($delivery->assigned_to === $c->id)>{{ $c->name }} ({{ \App\Support\StaffRoles::label($c->role) }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label small" for="assign-provider">Hoặc đơn vị vận chuyển</label>
                            <select class="form-select form-select-sm" id="assign-provider" name="provider_integration_id">
                                <option value="">Không dùng</option>
                                @foreach($providers as $p)
                                    <option value="{{ $p->id }}" @selected(($delivery->meta['provider_integration_id'] ?? null) === $p->id)>{{ $p->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-12"><button class="btn btn-sm btn-outline-primary" type="submit">Lưu phân công</button></div>
                    </form>
                </div>
            </div>
        </div>
    @endif

    @if(in_array($delivery->status, ['waiting', 'dispatched', 'failed'], true))
        <div class="col-md-6">
            <div class="card">
                <div class="card-header fw-semibold">Cập nhật trạng thái giao hàng</div>
                <div class="card-body d-flex flex-column gap-3">
                    @if(in_array($delivery->status, ['waiting', 'failed'], true))
                        <form method="post" action="{{ route('c08.status', $delivery->id) }}">
                            @csrf
                            <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                            <input type="hidden" name="status" value="dispatched">
                            <button class="btn btn-primary btn-sm" type="submit">{{ $delivery->status === 'failed' ? 'Giao lại (Xuất giao)' : 'Bắt đầu xuất giao' }}</button>
                        </form>
                    @endif

                    @if($delivery->status === 'dispatched')
                        <form method="post" action="{{ route('c08.status', $delivery->id) }}" class="border rounded p-2">
                            @csrf
                            <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                            <input type="hidden" name="status" value="delivered">
                            <label class="form-label small">Số tiền người giao đã thu của khách (₫)</label>
                            <div class="input-group input-group-sm">
                                <input class="form-control" type="number" min="0" name="cod_received" value="{{ $delivery->payment_summary['outstanding'] }}" required>
                                <button class="btn btn-success" type="submit">Xác nhận đã giao</button>
                            </div>
                        </form>

                        <form method="post" action="{{ route('c08.fail', $delivery->id) }}" class="border rounded p-2">
                            @csrf
                            <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                            <div class="mb-2">
                                <label class="form-label small">Lý do giao thất bại (bắt buộc)</label>
                                <input class="form-control form-control-sm" name="failure_reason" maxlength="255" required placeholder="Khách không nghe máy, sai địa chỉ...">
                            </div>
                            <div class="mb-2">
                                <label class="form-label small">Phương án xử lý / liên hệ lại</label>
                                <select class="form-select form-select-sm" name="contact_action">
                                    @foreach($contactActions as $code => $label)
                                        <option value="{{ $code }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <button class="btn btn-warning btn-sm" type="submit">Báo giao thất bại</button>
                        </form>
                    @endif

                    @if($isCoordinator && $delivery->status === 'failed')
                        <form method="post" action="{{ route('c08.return', $delivery->id) }}" class="border border-danger rounded p-2">
                            @csrf
                            <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                            <div class="mb-2">
                                <label class="form-label small text-danger">Hoàn trả đơn về quán</label>
                                <input class="form-control form-control-sm" name="failure_reason" value="{{ $delivery->failure_reason }}" maxlength="255" required>
                            </div>
                            @if($delivery->payment_summary['net_paid'] > 0 && $isAdmin)
                                <div class="row g-2 mb-2">
                                    <div class="col-6">
                                        <select class="form-select form-select-sm" name="refund_action">
                                            <option value="refund_now">Hoàn tiền ngay</option>
                                            <option value="pending_refund">Ghi nhận chờ hoàn</option>
                                        </select>
                                    </div>
                                    <div class="col-6">
                                        <select class="form-select form-select-sm" name="refund_method">
                                            <option value="transfer">Chuyển khoản</option>
                                            <option value="cash">Tiền mặt</option>
                                        </select>
                                    </div>
                                </div>
                            @endif
                            <button class="btn btn-danger btn-sm" type="submit">Xử lý đơn trả lại</button>
                        </form>
                    @endif
                </div>
            </div>
        </div>
    @endif

    @if($isCoordinator && $delivery->status === 'delivered' && $delivery->cod_received > 0)
        <div class="col-md-6">
            <div class="card">
                <div class="card-header fw-semibold">Nhận tiền người giao nộp về quầy</div>
                <div class="card-body">
                    @if($delivery->reconciled_at)
                        <div class="alert alert-success mb-0">
                            Đã nhận về quầy <strong>{{ $money($delivery->cod_received) }}</strong> lúc {{ \App\Support\VnDate::show($delivery->reconciled_at) }}.
                        </div>
                    @else
                        <form method="post" action="{{ route('c08.reconcile', $delivery->id) }}">
                            @csrf
                            <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                            <div class="mb-2">
                                <label class="form-label small">Số tiền người giao nộp (₫)</label>
                                <input class="form-control form-control-sm" type="number" name="amount" min="1" value="{{ $delivery->cod_received }}" required>
                            </div>
                            <label class="form-check small mb-3">
                                <input class="form-check-input" type="checkbox" name="received" value="1" required>
                                <span class="form-check-label">Đã đếm và nhận đủ tiền của đơn này</span>
                            </label>
                            <button class="btn btn-primary btn-sm" type="submit">Nhận tiền vào ca đang mở</button>
                        </form>
                    @endif
                </div>
            </div>
        </div>
    @endif
</div>
@endsection
