@extends('layouts.site')
@section('title', 'Tài khoản · '.$shop['shop_name'])
@php
    $money = fn ($amount) => number_format((int) $amount, 0, ',', '.').' ₫';
    $bookingStatuses = \App\Http\Controllers\ReservationController::STATUSES;
    $orderStatus = function (object $order): array {
        if ($order->status === 'cancelled') {
            return ['Đã hủy', 'bad'];
        }
        if ($order->status === 'completed') {
            return ['Hoàn tất', 'ok'];
        }
        if ($order->batch_status === 'pending') {
            return ['Chờ xác nhận', ''];
        }

        return ['Đang xử lý', ''];
    };
    // Accepted orders show the bill to pay (after any discount); orders still waiting show the dishes' price.
    $orderTotal = function (object $order): ?int {
        if ($order->status === 'cancelled') {
            return null;
        }

        return $order->summary !== null ? (int) $order->summary['payable'] : (int) $order->items_total;
    };
    $bookingTone = fn (string $status): string => match ($status) {
        'confirmed', 'arrived' => 'ok',
        'rejected', 'cancelled', 'no_show' => 'bad',
        default => '',
    };
    $sections = [
        'tich-diem' => 'Điểm & voucher',
        'don-hang' => 'Đơn đặt món',
        'dat-ban' => 'Đặt bàn',
        'yeu-thich' => 'Món yêu thích',
        'thong-tin' => 'Thông tin cá nhân',
        'nhan-tin' => 'Nhận tin',
        'mat-khau' => 'Mật khẩu',
        'xoa-tai-khoan' => 'Xóa tài khoản',
    ];
@endphp
@section('content')
<div class="s-page-head">
    <div class="s-wrap" style="display:flex;flex-wrap:wrap;gap:16px;align-items:center;justify-content:space-between">
        <div><h1>Xin chào, {{ $customer->name }}</h1><p>{{ $customer->email }}</p></div>
        <form method="post" action="{{ route('customer.logout') }}">
            @csrf
            <button class="s-btn ghost small" type="submit" style="color:#fff;border-color:rgba(255,255,255,.6)">Đăng xuất</button>
        </form>
    </div>
</div>

<div class="s-wrap" style="margin-top:20px">
    <nav class="s-chips" aria-label="Các mục trong tài khoản">
        @foreach($sections as $anchor => $label)
            <a class="s-chip" href="#{{ $anchor }}">{{ $label }}</a>
        @endforeach
    </nav>
</div>

<section class="s-section" id="tich-diem">
    <div class="s-wrap s-split" style="align-items:start">
        <div class="s-panel">
            <h2>Điểm thành viên</h2>
            <p style="font-size:1.4rem;font-weight:800;margin:8px 0">{{ number_format((int) ($loyalty->points ?? 0), 0, ',', '.') }} điểm</p>
            <p><small>Hạng {{ match($loyalty->tier ?? 'standard') { 'gold' => 'Vàng', 'silver' => 'Bạc', default => 'Thường' } }} · 1.000 điểm khi đạt Vàng, 3.000 điểm khi đạt Bạc</small></p>
        </div>
        <div class="s-panel">
            <h2>Voucher khả dụng</h2>
            @if($availableVouchers->isEmpty())
                <p class="s-empty">Hiện chưa có mã ưu đãi đang mở.</p>
            @else
                <ul>
                @foreach($availableVouchers as $voucher)
                    <li><strong>{{ $voucher->code }}</strong> — {{ $voucher->name }} · {{ $voucher->type === 'percent' ? $voucher->value.'%' : $money($voucher->value) }}</li>
                @endforeach
                </ul>
            @endif
        </div>
    </div>
</section>

<section class="s-section" id="don-hang">
    <div class="s-wrap">
        <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between">
            <h2 style="margin:0">Đơn đặt món</h2>
            <a class="s-btn small" href="{{ route('site.menu') }}">Đặt món mới</a>
        </div>
        <p><small>Đơn bạn đặt khi đã đăng nhập sẽ hiện ở đây. Bấm “Xem đơn” để theo dõi trạng thái.</small></p>
        @if($orders->isEmpty())
            <p class="s-empty">Bạn chưa có đơn nào. <a href="{{ route('site.menu') }}">Xem thực đơn</a></p>
        @else
            <div style="overflow-x:auto">
                <table class="s-table">
                    <thead><tr><th scope="col">Đơn</th><th scope="col">Đặt lúc</th><th scope="col">Giờ lấy</th><th scope="col">Tổng tiền</th><th scope="col">Trạng thái</th><th scope="col"><span class="visually-hidden">Xem</span></th></tr></thead>
                    <tbody>
                        @foreach($orders as $order)
                            @php
                                [$statusText, $statusTone] = $orderStatus($order);
                                $total = $orderTotal($order);
                            @endphp
                            <tr>
                                <td>Mang đi{{ $order->pickup_number ? ' #'.$order->pickup_number : '' }}</td>
                                <td>{{ \Carbon\Carbon::parse($order->created_at)->format('d/m/Y H:i') }}</td>
                                <td>{{ $order->pickup_at ? \Carbon\Carbon::parse($order->pickup_at)->format('H:i d/m') : '—' }}</td>
                                <td>
                                    {{ $total !== null ? $money($total) : '—' }}
                                    @if($total !== null && $order->summary === null)<small style="display:block;color:var(--s-muted)">Tạm tính</small>@endif
                                    @if(($order->summary['status'] ?? null) === 'paid')<small style="display:block;color:var(--s-muted)">Đã thanh toán</small>@elseif(($order->summary['status'] ?? null) === 'refunded')<small style="display:block;color:var(--s-muted)">Đã hoàn tiền</small>@endif
                                </td>
                                <td><span class="s-pill {{ $statusTone }}">{{ $statusText }}</span></td>
                                <td>@if($order->tracking_token)<a href="{{ route('site.order', $order->tracking_token) }}">Xem đơn</a>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if($orders->count() >= ($orderLimit ?? 30))<p><small>Đang hiện {{ $orders->count() }} đơn gần nhất.</small></p>@endif
        @endif
    </div>
</section>

<section class="s-section alt" id="dat-ban">
    <div class="s-wrap">
        <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between">
            <h2 style="margin:0">Lịch đặt bàn</h2>
            <a class="s-btn small" href="{{ route('site.booking') }}">Đặt bàn mới</a>
        </div>
        @if($reservations->isEmpty())
            <p class="s-empty" style="margin-top:16px">Bạn chưa có lịch đặt bàn nào.</p>
        @else
            <div style="overflow-x:auto;margin-top:16px">
                <table class="s-table">
                    <thead><tr><th scope="col">Mã</th><th scope="col">Thời gian</th><th scope="col">Số khách</th><th scope="col">Trạng thái</th></tr></thead>
                    <tbody>
                        @foreach($reservations as $booking)
                            <tr>
                                <td><a href="{{ route('site.booking.show', $booking->code) }}">{{ $booking->code }}</a></td>
                                <td>{{ \Carbon\Carbon::parse($booking->reserved_at)->format('d/m/Y H:i') }}</td>
                                <td>{{ $booking->guests }} khách</td>
                                <td><span class="s-pill {{ $bookingTone($booking->status) }}">{{ $bookingStatuses[$booking->status] ?? $booking->status }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</section>

<section class="s-section" id="yeu-thich">
    <div class="s-wrap">
        <h2>Món yêu thích</h2>
        @if($favorites->isEmpty())
            <p class="s-empty">Chưa có món yêu thích. Bấm “Thêm vào yêu thích” ở trang chi tiết món để lưu lại. <a href="{{ route('site.menu') }}">Xem thực đơn</a></p>
        @else
            <div class="s-grid">
                @foreach($favorites as $product)
                    <article class="s-card {{ $product->orderable ? '' : 'is-out' }}">
                        <a class="s-card-link" href="{{ route('site.product', $product->id) }}">
                            <div class="s-thumb">@if($product->image)<img src="{{ $product->image }}" alt="{{ $product->name }}" loading="lazy">@else<span aria-hidden="true">{{ $product->category_icon ?: '☕' }}</span>@endif</div>
                        </a>
                        <div class="s-card-body">
                            @if(! $product->orderable)<div><span class="s-tag out">Tạm hết</span></div>@endif
                            <h3><a class="s-card-link" href="{{ route('site.product', $product->id) }}">{{ $product->name }}</a></h3>
                            <span class="s-price">Từ {{ $money($product->from_price) }}</span>
                            <form method="post" action="{{ route('customer.favorite', $product->id) }}">
                                @csrf
                                <button class="s-btn light small" type="submit">Bỏ yêu thích</button>
                            </form>
                        </div>
                    </article>
                @endforeach
            </div>
        @endif
    </div>
</section>

<section class="s-section alt" id="thong-tin">
    <div class="s-wrap s-split" style="align-items:start">
        <div class="s-panel">
            <h2>Thông tin cá nhân</h2>
            <form class="s-form" method="post" action="{{ route('customer.profile') }}">
                @csrf
                <div class="s-field">
                    <label for="profile-name">Họ và tên</label>
                    <input id="profile-name" name="name" maxlength="80" autocomplete="name" value="{{ old('name', $customer->name) }}" required>
                </div>
                <div class="s-field">
                    <label for="profile-phone">Số điện thoại</label>
                    <input id="profile-phone" name="phone" type="tel" inputmode="tel" maxlength="20" autocomplete="tel" value="{{ old('phone', $customer->phone) }}">
                    <small>Điền sẵn khi bạn đặt món hoặc đặt bàn.</small>
                </div>
                <p><small>Email đăng nhập: <strong>{{ $customer->email }}</strong></small></p>
                @if($customer->email_verified_at)
                    <p><span class="s-pill ok">Email đã xác minh</span></p>
                @else
                    <p><span class="s-pill">Email chưa xác minh</span></p>
                    <form method="post" action="{{ route('customer.email.send') }}" class="s-form">@csrf<button class="s-btn light small" type="submit">Gửi mã xác minh</button></form>
                    <form method="post" action="{{ route('customer.email.verify') }}" class="s-form mt-2">@csrf
                        <div class="s-field"><label for="email-code">Mã xác minh 6 số</label><input id="email-code" name="email_code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required></div>
                        <button class="s-btn small" type="submit">Xác minh email</button>
                    </form>
                @endif
                <div><button class="s-btn small" type="submit">Lưu thông tin</button></div>
            </form>
        </div>
        <div class="s-panel" id="nhan-tin">
            <h2>Nhận tin khuyến mãi</h2>
            <form class="s-form" method="post" action="{{ route('customer.consent') }}">
                @csrf
                <label class="s-check">
                    <input type="checkbox" name="marketing_email" value="1" @checked($customer->marketing_email)>
                    <span>Nhận tin khuyến mãi và sự kiện qua email</span>
                </label>
                <label class="s-check">
                    <input type="checkbox" name="marketing_sms" value="1" @checked($customer->marketing_sms) @disabled(blank($customer->phone))>
                    <span>Nhận tin qua SMS tới số điện thoại trong hồ sơ@if(blank($customer->phone)) <small>(hãy thêm số điện thoại ở mục Thông tin cá nhân để chọn)</small>@endif</span>
                </label>
                @if($customer->marketing_consent_at)
                    <p><small>Đồng ý từ {{ \Carbon\Carbon::parse($customer->marketing_consent_at)->format('d/m/Y H:i') }}. Bỏ chọn cả hai để ngừng nhận tin.</small></p>
                @else
                    <p><small>Bạn chưa đồng ý nhận tin khuyến mãi.</small></p>
                @endif
                <div><button class="s-btn small" type="submit">Lưu lựa chọn</button></div>
            </form>
        </div>
    </div>
</section>

<section class="s-section" id="mat-khau">
    <div class="s-wrap s-split" style="align-items:start">
        <div class="s-panel">
            <h2>Đổi mật khẩu</h2>
            <form class="s-form" method="post" action="{{ route('customer.password.change') }}">
                @csrf
                <div class="s-field">
                    <label for="current-password">Mật khẩu hiện tại</label>
                    <input id="current-password" name="current_password" type="password" autocomplete="current-password" required>
                </div>
                <div class="s-field">
                    <label for="new-password">Mật khẩu mới</label>
                    <input id="new-password" name="password" type="password" minlength="8" autocomplete="new-password" required>
                    <small>Ít nhất 8 ký tự.</small>
                </div>
                <div class="s-field">
                    <label for="new-password-confirmation">Nhập lại mật khẩu mới</label>
                    <input id="new-password-confirmation" name="password_confirmation" type="password" minlength="8" autocomplete="new-password" required>
                </div>
                <div><button class="s-btn small" type="submit">Đổi mật khẩu</button></div>
            </form>
        </div>
        <div class="s-panel" id="xoa-tai-khoan">
            <h2>Xóa tài khoản</h2>
            <p>Thông tin cá nhân và món yêu thích của bạn sẽ bị xóa. Quán vẫn giữ sổ sách bán hàng nhưng không còn tên, số điện thoại hay email của bạn trong đó.</p>
            <details>
                <summary class="s-btn danger small">Tôi muốn xóa tài khoản</summary>
                <form class="s-form" method="post" action="{{ route('customer.destroy') }}" style="margin-top:14px">
                    @csrf
                    <div class="s-field">
                        <label for="delete-password">Nhập mật khẩu để xác nhận</label>
                        <input id="delete-password" name="password" type="password" autocomplete="current-password" required>
                    </div>
                    <p><small>Thao tác này không hoàn tác được.</small></p>
                    <div><button class="s-btn danger" type="submit">Xóa vĩnh viễn tài khoản</button></div>
                </form>
            </details>
        </div>
    </div>
</section>

<div class="s-wrap" style="text-align:center">
    <form method="post" action="{{ route('customer.logout') }}">
        @csrf
        <button class="s-btn light small" type="submit">Đăng xuất</button>
    </form>
</div>
@endsection
