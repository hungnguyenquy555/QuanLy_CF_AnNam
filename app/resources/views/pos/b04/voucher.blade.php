{{-- Ô nhập voucher của một đơn đang mở, dùng chung cho trang bàn, trang đơn và trang thanh toán (B04.16).
     $order, $summary, $money: đơn, tổng tiền và hàm định dạng tiền của trang gọi vào. --}}
@if($order->voucher_id)
    <p class="mb-2">Đang dùng mã <strong>{{ $order->voucher_code }}</strong>, giảm <strong class="text-success">{{ $money($order->voucher_discount) }}</strong>.</p>
    @if($summary['net_paid'] > 0)
        <div class="form-text mb-0">Đơn đã thu tiền nên không đổi mã được nữa.</div>
    @else
        <form method="post" action="{{ route('b04.voucher.remove', $order->id) }}">@csrf
            <button class="btn btn-outline-secondary w-100"><i class="bi bi-x-circle me-1"></i>Gỡ mã</button>
        </form>
        <div class="form-text mb-0">Thêm hoặc hủy món thì số tiền giảm tự tính lại.</div>
    @endif
@elseif($summary['net_paid'] > 0)
    <div class="form-text mt-0">Đơn đã thu tiền nên không nhập voucher được nữa. Lần sau hãy nhập mã trước khi thu tiền.</div>
@elseif((int) $order->discount_amount > 0)
    <div class="form-text mt-0">Đơn đang có giảm giá khác. Bỏ giảm giá đó trước khi nhập voucher.</div>
@else
    <form method="post" action="{{ route('b04.voucher', $order->id) }}" class="row g-2">@csrf
        <div class="col-12"><input class="form-control text-uppercase" name="code" maxlength="40" placeholder="Mã voucher" aria-label="Mã voucher" autocomplete="off" value="{{ old('code') }}" required></div>
        <div class="col-12"><input class="form-control" name="phone" type="tel" inputmode="tel" maxlength="20" placeholder="SĐT khách (chỉ khi mã dành riêng)" aria-label="Số điện thoại khách, chỉ cần khi mã dành riêng cho khách" autocomplete="off" value="{{ old('phone') }}"></div>
        <div class="col-12 d-grid"><button class="btn btn-primary">Dùng voucher</button></div>
    </form>
@endif
