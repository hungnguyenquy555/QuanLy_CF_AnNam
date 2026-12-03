@php
    $role = auth()->user()->role;
    $canCollect = in_array($role, ['owner', 'cashier'], true);
    $isOwner = $role === 'owner';
    $money = fn ($value) => number_format((int) $value, 0, ',', '.').' ₫';
    $summary = $context['summary'];
    $batches = $context['batches'];
    $items = $context['items'];
    $isOpen = $order->status === 'open';
    $refundable = $isOpen ? $summary['credit'] : $summary['net_paid'];
    $itemStatusLabels = ['pending' => 'Chờ pha', 'preparing' => 'Đang pha', 'ready' => 'Sẵn sàng', 'served' => 'Đã giao', 'cancelled' => 'Đã hủy'];
    $itemStatusBadges = ['pending' => 'bg-secondary-subtle text-secondary-emphasis', 'preparing' => 'bg-warning-subtle text-warning-emphasis', 'ready' => 'bg-info-subtle text-info-emphasis', 'served' => 'bg-success-subtle text-success-emphasis', 'cancelled' => 'bg-danger-subtle text-danger-emphasis'];
    $paymentStatusBadges = ['none' => 'bg-secondary-subtle text-secondary-emphasis', 'unpaid' => 'bg-warning-subtle text-warning-emphasis', 'partial' => 'bg-info-subtle text-info-emphasis', 'paid' => 'bg-success-subtle text-success-emphasis', 'partially_refunded' => 'bg-primary-subtle text-primary-emphasis', 'refunded' => 'bg-danger-subtle text-danger-emphasis'];
    $showSide = $canCollect && ($isOpen || ($isOwner && $refundable > 0));
@endphp

<div class="row g-3 mb-4">
    <div class="col-6 col-lg-3">
        <div class="card stats-card h-100"><div class="card-body">
            <p class="h6 mb-1 text-muted">Tiền món</p><div class="h4 mb-0">{{ $money($summary['subtotal']) }}</div>
            @if($summary['discount'] > 0)<small class="text-success">Giảm {{ $money($summary['discount']) }}</small>@endif
        </div></div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card stats-card h-100"><div class="card-body">
            <p class="h6 mb-1 text-muted">Phải trả</p><div class="h4 mb-0">{{ $money($summary['payable']) }}</div>
        </div></div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card stats-card h-100"><div class="card-body">
            <p class="h6 mb-1 text-muted">Đã thu</p><div class="h4 mb-0">{{ $money($summary['net_paid']) }}</div>
            @if($summary['refunded'] > 0)<small class="text-danger">Đã hoàn {{ $money($summary['refunded']) }}</small>@endif
        </div></div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card stats-card h-100"><div class="card-body">
            <p class="h6 mb-1 text-muted">{{ $summary['credit'] > 0 ? 'Khách trả dư' : 'Còn phải thu' }}</p>
            <div class="h4 mb-0 {{ $summary['credit'] > 0 ? 'text-danger' : '' }}">{{ $money($summary['credit'] > 0 ? $summary['credit'] : $summary['outstanding']) }}</div>
            <span class="badge {{ $paymentStatusBadges[$summary['status']] }}">{{ \App\Support\OrderLedger::PAYMENT_STATUS_LABELS[$summary['status']] }}</span>
        </div></div>
    </div>
</div>

<div class="row g-4">
    <div class="{{ $showSide ? 'col-xl-7' : 'col-12' }}">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h2 class="h5 mb-0">Chi tiết lượt gọi</h2>
            <small class="text-muted">{{ $batches->count() }} lượt gọi</small>
        </div>
        @foreach($batches as $batch)
        <div class="card mb-3">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <strong>Lượt #{{ $batch->id }} · {{ \Carbon\Carbon::parse($batch->created_at)->format('H:i') }}</strong>
                <div class="d-flex align-items-center gap-2">
                    @if($batch->status === 'confirmed')<a class="btn btn-link btn-sm p-0" href="{{ route('staff.print-ticket', $batch->id) }}" target="_blank"><i class="bi bi-printer"></i> In phiếu pha chế</a>@endif
                    <span class="badge {{ $batch->status === 'pending' ? 'bg-warning-subtle text-warning-emphasis' : ($batch->status === 'rejected' ? 'bg-danger-subtle text-danger-emphasis' : 'bg-success-subtle text-success-emphasis') }}">{{ ['pending' => 'Chờ xác nhận', 'confirmed' => 'Đã xác nhận', 'rejected' => 'Đã từ chối'][$batch->status] }}</span>
                </div>
            </div>
            @if($batch->rejection_reason)<div class="card-body pb-0"><p class="text-muted small mb-0"><i class="bi bi-x-circle me-1"></i>{{ $batch->rejection_reason }}</p></div>@endif
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <tbody>
                    @foreach($items[$batch->id] ?? [] as $item)
                        @php
                            $canCancelItem = $canCollect && $isOpen && $batch->status === 'confirmed' && $item->status !== 'cancelled'
                                && ($item->status !== 'served' || $isOwner);
                        @endphp
                        <tr class="{{ $item->status === 'cancelled' ? 'text-muted' : '' }}">
                            <td class="ps-3">
                                <span class="{{ $item->status === 'cancelled' ? 'text-decoration-line-through' : '' }}">{{ $item->quantity }} × {{ $item->name_snapshot }}@if($item->size_name_snapshot) · Size {{ $item->size_name_snapshot }}@endif</span>
                                @foreach(json_decode($item->toppings_snapshot ?? '[]', true) ?: [] as $topping)<span class="text-muted small"> + {{ $topping['name'] }}</span>@endforeach
                                @foreach(json_decode($item->options_snapshot ?? '[]', true) ?: [] as $option)<span class="badge text-bg-light border ms-1">{{ $option['value'] }}</span>@endforeach
                                @if($item->note)<div class="small text-muted"><i class="bi bi-chat-left-text me-1"></i>{{ $item->note }}</div>@endif
                                @if($item->status === 'cancelled' && $item->cancel_reason)<div class="small text-danger"><i class="bi bi-x-circle me-1"></i>Lý do hủy: {{ $item->cancel_reason }}</div>@endif
                            </td>
                            <td class="text-end text-nowrap {{ $item->status === 'cancelled' ? 'text-decoration-line-through' : '' }}">{{ $money($item->line_total) }}</td>
                            <td class="text-end pe-3 text-nowrap">
                                <span class="badge {{ $itemStatusBadges[$item->status] ?? 'bg-secondary-subtle text-secondary-emphasis' }}">{{ $itemStatusLabels[$item->status] ?? $item->status }}</span>
                                @if($canCancelItem)
                                    <button class="btn btn-link btn-sm text-danger p-0 ms-2" type="button" data-bs-toggle="collapse" data-bs-target="#cancel-item-{{ $item->id }}" aria-expanded="false" aria-controls="cancel-item-{{ $item->id }}">Hủy</button>
                                @endif
                            </td>
                        </tr>
                        @if($canCancelItem)
                        <tr class="collapse" id="cancel-item-{{ $item->id }}">
                            <td colspan="3" class="px-3 bg-body-tertiary">
                                <form method="post" action="{{ route('staff.items.cancel', $item->id) }}" class="input-group input-group-sm my-1">@csrf
                                    <input class="form-control" name="reason" maxlength="255" required placeholder="Lý do hủy (khách đổi ý, làm đổ, hết nguyên liệu...)" aria-label="Lý do hủy {{ $item->name_snapshot }}">
                                    <button class="btn btn-danger">Xác nhận hủy món</button>
                                </form>
                                <div class="form-text mt-0 mb-1">{{ $item->status === 'pending' ? 'Món chưa pha: nguyên liệu được giải phóng lại kho.' : 'Món đã bắt đầu pha: nguyên liệu được ghi nhận hao hụt.' }}</div>
                            </td>
                        </tr>
                        @endif
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
        @endforeach

        <div class="d-flex flex-wrap gap-2 mb-4">
            @if($canCollect)<a class="btn btn-outline-secondary" href="{{ route('staff.print-receipt', $order->id) }}" target="_blank"><i class="bi bi-printer me-1"></i> {{ $isOpen ? 'In phiếu tạm tính' : 'In hóa đơn' }}</a>@endif
            @if($canCollect && $table && $context['canReleaseWithoutPayment'])
                <form method="post" action="/staff/tables/{{ $table->id }}/close-empty">@csrf <button class="btn btn-outline-secondary"><i class="bi bi-door-open me-1"></i> Giải phóng bàn (không có tiền cần thu)</button></form>
            @endif
        </div>

        @if($context['payments']->isNotEmpty() || $context['refunds']->isNotEmpty())
        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-clock-history me-2"></i>Lịch sử thu & hoàn tiền</h2></div>
            <ul class="list-group list-group-flush">
                @foreach($context['payments'] as $payment)
                <li class="list-group-item d-flex justify-content-between gap-2">
                    <span>
                        <i class="bi {{ $payment->method === 'cash' ? 'bi-cash' : 'bi-bank' }} me-1"></i>{{ $payment->method === 'cash' ? 'Tiền mặt' : 'Chuyển khoản' }}
                        <small class="text-muted">· {{ \Carbon\Carbon::parse($payment->created_at)->format('d/m H:i') }} · {{ $payment->user_name }}</small>
                        @if($payment->method === 'cash' && $payment->tendered)<br><small class="text-muted">Khách đưa {{ $money($payment->tendered) }} · thối {{ $money($payment->change_given) }}</small>@endif
                        @if($payment->reference)<br><small class="text-muted">Mã giao dịch: {{ $payment->reference }}</small>@endif
                    </span>
                    <strong class="text-nowrap">+{{ $money($payment->amount) }}</strong>
                </li>
                @endforeach
                @foreach($context['refunds'] as $refund)
                <li class="list-group-item d-flex justify-content-between gap-2">
                    <span>
                        <i class="bi bi-arrow-counterclockwise me-1"></i>Hoàn {{ $refund->method === 'cash' ? 'tiền mặt' : 'chuyển khoản' }}
                        <small class="text-muted">· {{ \Carbon\Carbon::parse($refund->created_at)->format('d/m H:i') }} · {{ $refund->user_name }}</small>
                        <br><small class="text-muted">Lý do: {{ $refund->reason }}</small>
                    </span>
                    <strong class="text-nowrap text-danger">−{{ $money($refund->amount) }}</strong>
                </li>
                @endforeach
            </ul>
        </div>
        @endif
    </div>

    @if($showSide)
    <div class="col-xl-5">
        @if($isOpen && ! $shift)
            <div class="alert alert-warning d-flex justify-content-between align-items-center gap-2">
                <span><i class="bi bi-exclamation-triangle me-1"></i>Chưa mở ca bán hàng nên chưa thu tiền được.</span>
                <a class="btn btn-sm btn-warning text-nowrap" href="{{ route('staff.shift') }}">Mở ca</a>
            </div>
        @endif

        @if($isOpen && $summary['outstanding'] > 0)
        <div class="card mb-4">
            <div class="card-header"><h2 class="h5 mb-0"><i class="bi bi-cash-stack me-2"></i>Thu tiền</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('staff.orders.pay', $order->id) }}" data-payment-form>
                    @csrf
                    <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                    <div class="btn-group w-100 mb-3" role="group" aria-label="Phương thức thanh toán">
                        <input type="radio" class="btn-check" name="method" id="method-cash" value="cash" checked>
                        <label class="btn btn-outline-primary" for="method-cash"><i class="bi bi-cash me-1"></i>Tiền mặt</label>
                        <input type="radio" class="btn-check" name="method" id="method-transfer" value="transfer">
                        <label class="btn btn-outline-primary" for="method-transfer"><i class="bi bi-bank me-1"></i>Chuyển khoản</label>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="pay-amount">Số tiền thu lần này</label>
                        <input class="form-control form-control-lg" type="number" id="pay-amount" name="amount" value="{{ $summary['outstanding'] }}" min="1" max="{{ $summary['outstanding'] }}" required>
                        <div class="form-text">Còn phải thu {{ $money($summary['outstanding']) }}. Nhập ít hơn để chia nhiều lần hoặc nhiều phương thức.</div>
                    </div>
                    <div class="mb-3" data-cash-only>
                        <label class="form-label" for="pay-tendered">Khách đưa</label>
                        <input class="form-control" type="number" id="pay-tendered" name="tendered" min="0" placeholder="Bỏ trống nếu khách đưa đúng số tiền">
                        <div class="d-flex flex-wrap gap-1 mt-2" aria-label="Mệnh giá nhanh">
                            @foreach([50000, 100000, 200000, 500000] as $note)
                                <button type="button" class="btn btn-sm btn-outline-secondary" data-tender="{{ $note }}">{{ number_format($note / 1000) }}k</button>
                            @endforeach
                        </div>
                        <div class="mt-2 fw-semibold" data-change-output></div>
                    </div>
                    <div data-transfer-only class="d-none">
                        @if($shop['bank_account_number'])
                            <div class="alert alert-light border small py-2">{{ $shop['bank_name'] }} · <strong>{{ $shop['bank_account_number'] }}</strong> · {{ $shop['bank_account_name'] }}</div>
                        @endif
                        <div class="mb-3">
                            <label class="form-label" for="pay-reference">Mã giao dịch (nếu có)</label>
                            <input class="form-control" id="pay-reference" name="reference" maxlength="80" placeholder="Mã tham chiếu trên app ngân hàng">
                        </div>
                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" id="transfer_verified" name="transfer_verified" value="1">
                            <label class="form-check-label" for="transfer_verified">Tôi đã thấy tiền về tài khoản quán (không dựa vào ảnh chụp màn hình của khách)</label>
                        </div>
                    </div>
                    <button class="btn btn-primary w-100" @disabled(! $shift)><i class="bi bi-check2-circle me-1"></i> Ghi nhận thanh toán</button>
                </form>
            </div>
        </div>
        @endif

        @if($isOpen && $summary['subtotal'] > 0)
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0"><i class="bi bi-percent me-2"></i>Giảm giá đơn</h2>
                @if($summary['discount'] > 0)<span class="badge bg-success-subtle text-success-emphasis">Đang giảm {{ $money($summary['discount']) }}</span>@endif
            </div>
            <div class="card-body">
                @if($order->discount_reason)<p class="small text-muted mb-2">Lý do hiện tại: {{ $order->discount_reason }}</p>@endif
                <form method="post" action="{{ route('staff.orders.discount', $order->id) }}" class="row g-2">@csrf
                    <div class="col-5">
                        <select class="form-select" name="type" aria-label="Kiểu giảm giá">
                            <option value="amount">Số tiền (₫)</option>
                            <option value="percent">Phần trăm (%)</option>
                        </select>
                    </div>
                    <div class="col-7"><input class="form-control" type="number" name="value" min="0" value="0" aria-label="Mức giảm" required></div>
                    <div class="col-12"><input class="form-control" name="reason" maxlength="255" placeholder="Lý do (khách quen, khuyến mãi, bù món chậm...)" aria-label="Lý do giảm giá"></div>
                    <div class="col-12 d-grid"><button class="btn btn-outline-primary">Áp dụng giảm giá</button></div>
                </form>
                <div class="form-text">Nhập 0 để bỏ giảm giá. @if(! $isOwner)Thu ngân được giảm tối đa {{ $shop['cashier_discount_limit'] }}% tiền món.@endif</div>
            </div>
        </div>
        @endif

        @if($isOwner && $refundable > 0)
        <div class="card mb-4 border-danger-subtle">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-arrow-counterclockwise me-2"></i>Hoàn tiền</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('staff.orders.refund', $order->id) }}" class="row g-2" onsubmit="return confirm('Xác nhận hoàn tiền cho khách?')">@csrf
                    <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                    <div class="col-5">
                        <select class="form-select" name="method" aria-label="Hoàn bằng">
                            <option value="cash">Tiền mặt</option>
                            <option value="transfer">Chuyển khoản</option>
                        </select>
                    </div>
                    <div class="col-7"><input class="form-control" type="number" name="amount" min="1" max="{{ $refundable }}" value="{{ $refundable }}" aria-label="Số tiền hoàn" required></div>
                    <div class="col-12"><input class="form-control" name="reason" maxlength="255" required placeholder="Lý do hoàn tiền" aria-label="Lý do hoàn tiền"></div>
                    <div class="col-12 d-grid"><button class="btn btn-outline-danger">Hoàn tiền</button></div>
                </form>
                <div class="form-text">Hoàn tối đa {{ $money($refundable) }}. Hoàn tiền mặt được trừ vào két của ca đang mở.</div>
            </div>
        </div>
        @endif
    </div>
    @endif
</div>

@once
@push('head')
<script>
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-payment-form]').forEach((form) => {
        const amount = form.querySelector('[name=amount]');
        const tendered = form.querySelector('[name=tendered]');
        const output = form.querySelector('[data-change-output]');
        const format = (value) => new Intl.NumberFormat('vi-VN').format(value) + ' ₫';
        const update = () => {
            const isCash = form.querySelector('[name=method]:checked').value === 'cash';
            form.querySelectorAll('[data-cash-only]').forEach((el) => el.classList.toggle('d-none', !isCash));
            form.querySelectorAll('[data-transfer-only]').forEach((el) => el.classList.toggle('d-none', isCash));
            const given = Number(tendered.value || 0);
            const due = Number(amount.value || 0);
            output.textContent = given === 0 ? '' : (given >= due ? 'Tiền thối: ' + format(given - due) : 'Khách đưa còn thiếu ' + format(due - given));
            output.className = 'mt-2 fw-semibold ' + (given >= due ? 'text-success' : 'text-danger');
        };
        form.querySelectorAll('[name=method]').forEach((input) => input.addEventListener('change', update));
        [amount, tendered].forEach((input) => input.addEventListener('input', update));
        form.querySelectorAll('[data-tender]').forEach((button) => button.addEventListener('click', () => { tendered.value = button.dataset.tender; update(); }));
        update();
    });
});
</script>
@endpush
@endonce
