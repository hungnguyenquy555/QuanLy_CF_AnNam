@php
    $role = auth()->user()->role;
    $canCollect = in_array($role, ['owner', 'manager', 'cashier'], true);
    $isOwner = $role === 'owner';
    $money = fn ($value) => number_format((int) $value, 0, ',', '.').' ₫';
    $summary = $context['summary'];
    $cardDiscount = (int) ($summary['member_card_discount'] ?? 0);
    $batches = $context['batches'];
    $items = $context['items'];
    $isOpen = $order->status === 'open';
    $refundable = $isOpen ? $summary['credit'] : $summary['net_paid'];
    $itemStatusLabels = ['pending' => 'Chờ pha', 'preparing' => 'Đang pha', 'ready' => 'Chờ mang ra', 'served' => 'Đã giao', 'cancelled' => 'Đã hủy'];
    $batchStatusLabels = ['pending' => 'Chờ xác nhận', 'confirmed' => 'Đã xác nhận', 'rejected' => 'Đã từ chối'];
    $paymentStatusBadges = ['none' => 'bg-secondary-subtle text-secondary-emphasis', 'unpaid' => 'bg-warning-subtle text-warning-emphasis', 'partial' => 'bg-info-subtle text-info-emphasis', 'paid' => 'bg-success-subtle text-success-emphasis', 'partially_refunded' => 'bg-primary-subtle text-primary-emphasis', 'refunded' => 'bg-danger-subtle text-danger-emphasis'];
    $activeItems = $batches->where('status', 'confirmed')->flatMap(fn ($batch) => $items[$batch->id] ?? collect())->where('status', '!=', 'cancelled');
    $canPay = $canCollect && $isOpen && $summary['outstanding'] > 0;
    $hasQr = \App\Support\VietQr::isConfigured();
    [$dueLabel, $dueAmount, $dueClass] = match (true) {
        $summary['credit'] > 0 => ['Khách trả dư', $summary['credit'], 'text-danger'],
        $summary['outstanding'] > 0 => ['Còn phải thu', $summary['outstanding'], ''],
        default => [$isOpen ? 'Đã thu đủ' : 'Đã thanh toán', $summary['net_paid'], 'text-success'],
    };
@endphp

<div class="row g-4 align-items-start">
    <p class="mb-0"><span class="badge bg-secondary-subtle text-secondary-emphasis">{{ \App\Support\OrderLedger::workflow($order) }}</span></p>
    <div class="col-lg-7 col-xxl-8">
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0"><i class="bi bi-cup-hot me-2"></i>Món đã gọi</h2>
                <small class="text-muted">{{ $activeItems->sum('quantity') }} món · {{ $batches->count() }} lượt gọi</small>
            </div>
            @forelse($batches as $batch)
                <div class="batch-head">
                    <span class="batch-title">Lượt {{ $loop->iteration }} · {{ \Carbon\Carbon::parse($batch->created_at)->format('H:i') }}</span>
                    <small>{{ ['pos' => 'POS', 'qr' => 'QR tại bàn', 'web' => 'Website'][$batch->source] ?? $batch->source }}</small>
                    <span class="batch-status is-{{ $batch->status }}">{{ $batchStatusLabels[$batch->status] }}</span>
                    @if($batch->status === 'confirmed')@include('staff.partials.ticket-print', ['batchId' => $batch->id, 'class' => 'btn btn-sm btn-outline-secondary', 'formClass' => 'ms-auto', 'slotText' => ' Phiếu pha chế'])@endif
                </div>
                @if($batch->rejection_reason)<p class="batch-note"><i class="bi bi-x-circle me-1"></i>{{ $batch->rejection_reason }}</p>@endif
                <ul class="order-lines">
                @foreach($items[$batch->id] ?? [] as $item)
                    @php
                        $canCancelItem = $canCollect && $isOpen && $batch->status === 'confirmed' && $item->status !== 'cancelled' && ($item->status !== 'served' || $isOwner);
                        $details = collect([$item->size_name_snapshot ? 'Size '.$item->size_name_snapshot : null])
                            ->merge(collect(json_decode($item->toppings_snapshot ?? '[]', true) ?: [])->map(fn ($topping) => '+ '.$topping['name']))
                            ->merge(collect(json_decode($item->options_snapshot ?? '[]', true) ?: [])->pluck('value'))
                            ->filter()->implode(' · ');
                    @endphp
                    <li class="order-line {{ $item->status === 'cancelled' || $batch->status === 'rejected' ? 'is-void' : '' }}">
                        <x-dish-thumb :product-id="$item->product_id" size="md" />
                        <span class="order-qty">{{ $item->quantity }}×</span>
                        <div class="order-line-info">
                            <strong>{{ $item->name_snapshot }}</strong>
                            @if($details)<span class="order-line-detail">{{ $details }}</span>@endif
                            @if($item->note)<span class="order-line-note"><i class="bi bi-chat-left-text me-1"></i>{{ $item->note }}</span>@endif
                            @if($item->status === 'cancelled' && $item->cancel_reason)<span class="order-line-cancel"><i class="bi bi-x-circle me-1"></i>Lý do hủy: {{ $item->cancel_reason }}</span>@endif
                        </div>
                        <div class="order-line-side">
                            <span class="order-line-price">{{ $money($item->line_total) }}</span>
                            @if($batch->status === 'confirmed')<span class="item-state is-{{ $item->status }}">{{ $itemStatusLabels[$item->status] ?? $item->status }}</span>@endif
                            @if($canCancelItem)<button class="order-line-void" type="button" data-bs-toggle="collapse" data-bs-target="#cancel-item-{{ $item->id }}" aria-expanded="false" aria-controls="cancel-item-{{ $item->id }}">Hủy món</button>@endif
                        </div>
                    </li>
                    @if($canCancelItem)
                    <li class="collapse order-line-form" id="cancel-item-{{ $item->id }}">
                        <form method="post" action="{{ route('staff.items.cancel', $item->id) }}" class="input-group input-group-sm">@csrf
                            <input class="form-control" name="reason" maxlength="255" required placeholder="Lý do hủy (khách đổi ý, làm đổ, hết nguyên liệu...)" aria-label="Lý do hủy {{ $item->name_snapshot }}">
                            <button class="btn btn-danger">Xác nhận hủy</button>
                        </form>
                        <div class="form-text mb-0">{{ $item->status === 'pending' ? 'Món chưa pha: nguyên liệu được trả lại kho.' : 'Món đã bắt đầu pha: nguyên liệu được ghi nhận hao hụt.' }}</div>
                    </li>
                    @endif
                @endforeach
                </ul>
            @empty
                <div class="empty-state compact"><i class="bi bi-cup"></i><span>Chưa có món nào.</span></div>
            @endforelse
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
                        <br><small>{{ ['pending' => 'Chờ đối chiếu', 'succeeded' => 'Thành công', 'failed' => 'Thất bại', 'cancelled' => 'Đã hủy'][$payment->status] ?? $payment->status }}</small>
                        @if($payment->failure_reason)<br><small>{{ $payment->failure_reason }}</small>@endif
                        @if($canCollect && $payment->status === 'pending')
                            <form method="post" action="{{ route('staff.payment-attempts.resolve', [$order->id, $payment->id]) }}" class="mt-2">@csrf
                                <input class="form-control form-control-sm mb-2" name="reference" placeholder="Mã giao dịch ngân hàng thực nhận" aria-label="Mã giao dịch ngân hàng">
                                <label class="small d-block"><input type="checkbox" name="transfer_verified" value="1"> Đã đối chiếu tiền thực nhận</label>
                                <input class="form-control form-control-sm my-2" name="reason" placeholder="Lý do thất bại hoặc hủy" aria-label="Lý do xử lý giao dịch">
                                <button class="btn btn-sm btn-success" name="status" value="succeeded">Xác nhận đã nhận</button>
                                <button class="btn btn-sm btn-outline-danger" name="status" value="failed">Thất bại</button>
                                <button class="btn btn-sm btn-outline-secondary" name="status" value="cancelled">Hủy</button>
                            </form>
                        @endif
                    </span>
                    <strong class="text-nowrap">{{ $payment->status === 'succeeded' ? '+' : '' }}{{ $money($payment->amount) }}</strong>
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

    <div class="col-lg-5 col-xxl-4 bill-column">
        @if($canCollect && $isOpen)
        <details class="card mb-3"><summary class="card-header">Hủy toàn bộ đơn</summary>
            @if($summary['net_paid'] > 0 && $isOwner && $order->channel !== 'delivery')
            @php($paidMethods = $context['payments']->where('status', 'succeeded')->pluck('method')->unique())
            <form method="post" class="card-body" action="{{ route('staff.orders.cancel-refund', $order->id) }}" onsubmit="return confirm('Hủy toàn bộ đơn và hoàn {{ $money($summary['net_paid']) }} cho khách? Không khôi phục lại được.')">@csrf
                <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <input type="hidden" name="amount" value="{{ $summary['net_paid'] }}">
                <p class="small mb-2">Đơn đã thu <strong>{{ $money($summary['net_paid']) }}</strong>. Nút dưới hủy hết món, hoàn đủ số tiền này và giải phóng bàn.</p>
                <select class="form-select mb-2" name="method" aria-label="Hoàn tiền bằng">
                    <option value="cash" @selected($paidMethods->contains('cash'))>Hoàn tiền mặt (lấy từ két)</option>
                    <option value="transfer" @selected(! $paidMethods->contains('cash'))>Hoàn chuyển khoản</option>
                </select>
                @if($paidMethods->count() > 1)<p class="small text-muted mb-2">Khách đã trả bằng nhiều cách. Nút này hoàn tất cả theo một cách bạn chọn.</p>@endif
                <input class="form-control mb-2" name="reason" maxlength="255" placeholder="Lý do hủy đơn" aria-label="Lý do hủy đơn" required>
                <button class="btn btn-danger w-100">Hủy đơn và hoàn tiền</button>
            </form>
            @elseif($summary['net_paid'] > 0 && $order->channel !== 'delivery')
            <p class="card-body small mb-0">Đơn đã thu <strong>{{ $money($summary['net_paid']) }}</strong> nên chỉ chủ quán hủy được. Nhờ chủ quán đăng nhập, mở đơn này rồi bấm <strong>Hủy đơn và hoàn tiền</strong> ở đúng mục này.</p>
            @elseif($summary['net_paid'] > 0)
            <div class="card-body small">
                <p class="mb-2">Đơn đã thu <strong>{{ $money($summary['net_paid']) }}</strong> nên phải hoàn tiền trước khi hủy:</p>
                <ol class="mb-0 ps-3">
                    <li @class(['text-muted text-decoration-line-through' => $activeItems->isEmpty()])>Bấm <strong>Hủy món</strong> ở từng món.</li>
                    <li>{{ $isOwner ? 'Mở mục' : 'Nhờ chủ quán đăng nhập, mở đơn này rồi vào mục' }} <strong>Hoàn tiền</strong>.</li>
                    <li>Mở lại mục này để hủy đơn và giải phóng bàn.</li>
                </ol>
            </div>
            @else
            <form method="post" class="card-body" action="{{ route('staff.orders.cancel', $order->id) }}" onsubmit="return confirm('Hủy toàn bộ đơn này?')">@csrf
                <input class="form-control mb-2" name="reason" maxlength="255" placeholder="Lý do hủy đơn" aria-label="Lý do hủy đơn" required>
                <button class="btn btn-outline-danger">Hủy đơn</button>
            </form>
            @endif
        </details>
        @endif
        @if($canPay && $shift)
        <details class="card mb-3">
            <summary class="card-header">Tạo chuyển khoản chờ đối chiếu</summary>
            <form class="card-body" method="post" action="{{ route('staff.payment-attempts', $order->id) }}">@csrf
                <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <label class="form-label">Số tiền chuyển khoản<input class="form-control" name="amount" type="number" min="1" max="{{ $summary['outstanding'] }}" value="{{ $summary['outstanding'] }}" required></label>
                <button class="btn btn-outline-primary">Tạo giao dịch chờ</button>
            </form>
        </details>
        @endif
        <div class="card bill-card mb-3">
            <div class="bill-due">
                <span class="bill-due-label">{{ $dueLabel }}</span>
                <strong class="bill-due-amount {{ $dueClass }}">{{ $money($dueAmount) }}</strong>
                <span class="badge {{ $paymentStatusBadges[$summary['status']] }}">{{ \App\Support\OrderLedger::PAYMENT_STATUS_LABELS[$summary['status']] }}</span>
            </div>
            <dl class="bill-rows">
                <div><dt>Tiền món</dt><dd>{{ $money($summary['subtotal']) }}</dd></div>
                @if(($summary['delivery_fee'] ?? 0) > 0)<div><dt>Phí giao hàng</dt><dd>{{ $money($summary['delivery_fee']) }}</dd></div>@endif
                @if($summary['discount'] - $cardDiscount > 0)<div><dt>Giảm giá @if($order->discount_reason)<small>· {{ $order->discount_reason }}</small>@endif</dt><dd class="text-success">−{{ $money($summary['discount'] - $cardDiscount) }}</dd></div>@endif
                @if($cardDiscount > 0)<div><dt>Thẻ thành viên</dt><dd class="text-success">−{{ $money($cardDiscount) }}</dd></div>@endif
                <div class="is-strong"><dt>Phải trả</dt><dd>{{ $money($summary['payable']) }}</dd></div>
                <div><dt>Đã thu</dt><dd>{{ $money($summary['paid']) }}</dd></div>
                @if($summary['refunded'] > 0)<div><dt>Đã hoàn</dt><dd class="text-danger">−{{ $money($summary['refunded']) }}</dd></div>@endif
            </dl>

            @if($canPay)
            <div class="bill-pay">
                <h2 class="bill-section-title">Thu tiền</h2>
                @if(! $shift)
                    <div class="alert alert-warning d-flex justify-content-between align-items-center gap-2 py-2 small">
                        <span><i class="bi bi-exclamation-triangle me-1"></i>Chưa mở ca nên chưa thu tiền được.</span>
                        @if(\App\Support\StaffMenu::offers(auth()->user(), 'b06.index'))<a class="btn btn-sm btn-warning text-nowrap" href="{{ route('b06.index') }}">Mở ca</a>@endif
                    </div>
                @endif
                <form method="post" action="{{ route('staff.orders.pay', $order->id) }}" data-payment-form>
                    @csrf
                    <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                    <div class="method-toggle" role="radiogroup" aria-label="Phương thức thanh toán">
                        <input type="radio" class="btn-check" name="method" id="method-cash" value="cash" checked>
                        <label for="method-cash"><i class="bi bi-cash"></i> Tiền mặt</label>
                        <input type="radio" class="btn-check" name="method" id="method-transfer" value="transfer">
                        <label for="method-transfer"><i class="bi bi-qr-code"></i> Chuyển khoản</label>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="pay-amount">Số tiền thu lần này</label>
                        <div class="input-group">
                            <input class="form-control form-control-lg fw-bold" type="number" id="pay-amount" name="amount" value="{{ $summary['outstanding'] }}" min="1" max="{{ $summary['outstanding'] }}" required>
                            <span class="input-group-text">₫</span>
                        </div>
                        <div class="form-text">Nhập ít hơn để khách trả nhiều lần hoặc nhiều cách.</div>
                    </div>
                    <div class="mb-3" data-cash-only>
                        <label class="form-label" for="pay-tendered">Khách đưa</label>
                        <input class="form-control" type="number" id="pay-tendered" name="tendered" min="0" placeholder="Bỏ trống nếu khách đưa đúng số tiền">
                        <div class="tender-notes" aria-label="Mệnh giá nhanh">
                            @foreach([50000, 100000, 200000, 500000] as $note)
                                <button type="button" class="btn btn-sm btn-outline-secondary" data-tender="{{ $note }}">{{ number_format($note / 1000) }}k</button>
                            @endforeach
                        </div>
                        <div class="mt-2 fw-semibold" data-change-output></div>
                    </div>
                    <div data-transfer-only class="d-none">
                        @if($hasQr)
                            <div class="transfer-qr">
                                <img data-transfer-qr data-base="{{ route('staff.orders.transfer-qr', $order->id) }}" alt="Mã VietQR để khách quét chuyển khoản" width="200" height="200">
                                <div class="transfer-info">
                                    <span class="transfer-amount" data-transfer-amount>{{ $money($summary['outstanding']) }}</span>
                                    <span><strong>{{ $shop['bank_name'] }}</strong></span>
                                    <span class="font-monospace">{{ $shop['bank_account_number'] }}</span>
                                    @if($shop['bank_account_name'])<span>{{ $shop['bank_account_name'] }}</span>@endif
                                    <span class="text-muted">Nội dung: {{ \App\Support\VietQr::note($order) }}</span>
                                </div>
                            </div>
                            <p class="small text-muted mb-3">Khách mở app ngân hàng, quét mã: số tiền và nội dung đã điền sẵn.</p>
                        @else
                            <div class="alert alert-light border small py-2">
                                @if($shop['bank_account_number'])<div class="mb-1">{{ implode(' · ', array_filter([$shop['bank_name'], $shop['bank_account_number'], $shop['bank_account_name']])) }}</div>@endif
                                <i class="bi bi-qr-code me-1"></i>Chưa tạo được mã QR vì chưa {{ $shop['bank_account_number'] ? 'chọn ngân hàng' : 'chọn ngân hàng và nhập số tài khoản' }}.
                                @if($isOwner)<a href="{{ route('admin.settings') }}">Cấu hình ngay</a>@else Nhờ chủ quán cấu hình trong Cấu hình quán.@endif
                            </div>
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
                    <button class="btn btn-primary btn-lg w-100" @disabled(! $shift)><i class="bi bi-check2-circle me-1"></i> Ghi nhận thanh toán</button>
                </form>
            </div>
            @endif

            @if($canCollect)
            <div class="bill-actions">
                @php($hasPrinter = \App\Domains\Pos\Services\B05_Invoice\LanPrinter::enabled())
                @php($printLabel = $isOpen && ! ($summary['outstanding'] === 0 && $summary['net_paid'] > 0) ? 'In phiếu tạm tính' : 'In hóa đơn')
                @if($hasPrinter)
                    <form method="post" action="{{ route('staff.orders.print', $order->id) }}">@csrf <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}"><button class="btn btn-outline-primary w-100"><i class="bi bi-printer-fill me-1"></i> {{ $printLabel }}</button></form>
                @endif
                <a class="btn btn-outline-secondary" href="{{ route('staff.print-receipt', $hasPrinter ? $order->id : ['id' => $order->id, 'auto' => 1]) }}" target="_blank"><i class="bi {{ $hasPrinter ? 'bi-eye' : 'bi-printer' }} me-1"></i> {{ $hasPrinter ? 'Xem phiếu trên màn hình' : $printLabel }}</a>
                @if($table && $context['canReleaseWithoutPayment'])
                    <form method="post" action="/staff/tables/{{ $table->id }}/close-empty">@csrf <button class="btn btn-outline-secondary w-100"><i class="bi bi-door-open me-1"></i> Giải phóng bàn (không có tiền cần thu)</button></form>
                @endif
            </div>
            @endif
        </div>

        @if($canCollect && $isOpen && $summary['subtotal'] > 0)
        <details class="card fold-card mb-3" open>
            <summary class="card-header d-flex justify-content-between align-items-center">
                <span class="fold-title"><i class="bi bi-person-badge me-2"></i>Thẻ thành viên</span>
                @if($cardDiscount > 0)<span class="badge bg-success-subtle text-success-emphasis">Đã giảm {{ $money($cardDiscount) }}</span>@endif
            </summary>
            <div class="card-body">
                @if($cardDiscount > 0)
                    <form method="post" action="{{ route('e02.orders.paid-card.release', $order->id) }}">@csrf
                        <button class="btn btn-outline-secondary w-100"><i class="bi bi-x-circle me-1"></i>Gỡ giảm giá thẻ</button>
                    </form>
                @else
                    <form method="post" action="{{ route('e02.orders.paid-card.apply', $order->id) }}" class="input-group">@csrf
                        <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                        <input class="form-control" name="card" maxlength="30" placeholder="Mã thẻ hoặc SĐT khách" aria-label="Mã thẻ hoặc số điện thoại khách" required>
                        <button class="btn btn-primary">Giảm {{ $money($shop['member_card_daily_discount'] ?? 10000) }}</button>
                    </form>
                    <div class="form-text">Mỗi thẻ giảm một lần mỗi ngày. <a href="{{ route('e02.paid-cards') }}">Bán thẻ mới</a></div>
                @endif
            </div>
        </details>
        <details class="card fold-card mb-3" @if($order->voucher_id || old('code')) open @endif>
            <summary class="card-header d-flex justify-content-between align-items-center">
                <span class="fold-title"><i class="bi bi-ticket-perforated me-2"></i>Voucher</span>
                @if($order->voucher_id)<span class="badge bg-success-subtle text-success-emphasis">Đã giảm {{ $money($order->voucher_discount) }}</span>@endif
            </summary>
            <div class="card-body">@include('pos.b04.voucher')</div>
        </details>
        <details class="card fold-card mb-3" @if(! $order->voucher_id && (int) $order->discount_amount > 0) open @endif>
            <summary class="card-header d-flex justify-content-between align-items-center">
                <span class="fold-title"><i class="bi bi-percent me-2"></i>Giảm giá đơn</span>
                @if(! $order->voucher_id && (int) $order->discount_amount > 0)<span class="badge bg-success-subtle text-success-emphasis">Đang giảm {{ $money($order->discount_amount) }}</span>@endif
            </summary>
            <div class="card-body">
                @if($order->voucher_id)
                <div class="form-text mt-0">Đơn đang dùng voucher {{ $order->voucher_code }}. Gỡ mã ở mục Voucher trước khi giảm giá tay.</div>
                @else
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
                @endif
            </div>
        </details>
        @endif

        @if($isOwner && $refundable > 0)
        <details class="card fold-card mb-3">
            <summary class="card-header"><span class="fold-title"><i class="bi bi-arrow-counterclockwise me-2"></i>Hoàn tiền</span></summary>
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
        </details>
        @endif
    </div>
</div>

@once
@push('head')
<script>
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-payment-form]').forEach((form) => {
        const amount = form.querySelector('[name=amount]');
        const tendered = form.querySelector('[name=tendered]');
        const output = form.querySelector('[data-change-output]');
        const qr = form.querySelector('[data-transfer-qr]');
        const qrAmount = form.querySelector('[data-transfer-amount]');
        const format = (value) => new Intl.NumberFormat('vi-VN').format(value) + ' ₫';
        let qrTimer = null;
        const refreshQr = () => {
            if (! qr) { return; }
            const due = Math.min(Number(amount.max), Math.max(1, Math.floor(Number(amount.value || 0))));
            const src = qr.dataset.base + '?amount=' + due;
            if (qr.getAttribute('src') !== src) { qr.src = src; }
            qrAmount.textContent = format(due);
        };
        const update = () => {
            const isCash = form.querySelector('[name=method]:checked').value === 'cash';
            form.querySelectorAll('[data-cash-only]').forEach((el) => el.classList.toggle('d-none', ! isCash));
            form.querySelectorAll('[data-transfer-only]').forEach((el) => el.classList.toggle('d-none', isCash));
            const given = Number(tendered.value || 0);
            const due = Number(amount.value || 0);
            output.textContent = given === 0 ? '' : (given >= due ? 'Tiền thối: ' + format(given - due) : 'Khách đưa còn thiếu ' + format(due - given));
            output.className = 'mt-2 fw-semibold ' + (given >= due ? 'text-success' : 'text-danger');
            if (! isCash) { clearTimeout(qrTimer); qrTimer = setTimeout(refreshQr, 350); }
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
