@extends('layouts.metis')
@section('title', 'Cấu hình quán · '.$shop['shop_name'])
@section('topbar', 'Cấu hình quán')
@section('content')
<nav aria-label="breadcrumb">
    <ol class="breadcrumb mb-3">
        <li class="breadcrumb-item"><a href="{{ route('admin.dashboard') }}">Quản trị</a></li>
        <li class="breadcrumb-item active" aria-current="page">Cấu hình quán</li>
    </ol>
</nav>
<div class="mb-4">
    <h1 class="h3 mb-0">Cấu hình quán</h1>
    <p class="text-muted mb-0">Thông tin hiện trên menu QR, phiếu in và các quy định vận hành.</p>
</div>

<form method="post" action="{{ route('admin.settings') }}">@csrf
<div class="row g-4">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-shop me-2"></i>Thông tin quán</h2></div>
            <div class="card-body">
                <div class="mb-3"><label class="form-label" for="shop_name">Tên quán</label><input class="form-control" id="shop_name" name="shop_name" maxlength="80" value="{{ old('shop_name', $settings['shop_name']) }}" required></div>
                <div class="mb-3"><label class="form-label" for="shop_address">Địa chỉ</label><input class="form-control" id="shop_address" name="shop_address" maxlength="200" value="{{ old('shop_address', $settings['shop_address']) }}" placeholder="Số nhà, đường, phường, thành phố"></div>
                <div class="mb-3"><label class="form-label" for="shop_phone">Số điện thoại</label><input class="form-control" id="shop_phone" name="shop_phone" maxlength="30" value="{{ old('shop_phone', $settings['shop_phone']) }}"></div>
                <div class="mb-3"><label class="form-label" for="opening_hours">Giờ mở cửa</label><input class="form-control" id="opening_hours" name="opening_hours" maxlength="200" value="{{ old('opening_hours', $settings['opening_hours']) }}" placeholder="7:00 – 22:00 hằng ngày"></div>
                <div><label class="form-label" for="receipt_footer">Lời cảm ơn cuối phiếu</label><input class="form-control" id="receipt_footer" name="receipt_footer" maxlength="200" value="{{ old('receipt_footer', $settings['receipt_footer']) }}"></div>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-bank me-2"></i>Tài khoản nhận chuyển khoản</h2></div>
            <div class="card-body">
                <div class="mb-3"><label class="form-label" for="bank_name">Ngân hàng</label><input class="form-control" id="bank_name" name="bank_name" maxlength="80" value="{{ old('bank_name', $settings['bank_name']) }}" placeholder="Vietcombank"></div>
                <div class="mb-3"><label class="form-label" for="bank_account_number">Số tài khoản</label><input class="form-control" id="bank_account_number" name="bank_account_number" maxlength="30" inputmode="numeric" value="{{ old('bank_account_number', $settings['bank_account_number']) }}"></div>
                <div><label class="form-label" for="bank_account_name">Chủ tài khoản</label><input class="form-control" id="bank_account_name" name="bank_account_name" maxlength="80" value="{{ old('bank_account_name', $settings['bank_account_name']) }}"></div>
                <div class="form-text">In trên phiếu tạm tính để khách chuyển khoản. Thu ngân vẫn phải đối chiếu tiền thực nhận.</div>
            </div>
        </div>
        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-sliders me-2"></i>Quy định vận hành</h2></div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="cashier_discount_limit">Thu ngân được giảm giá tối đa (%)</label>
                    <input class="form-control" id="cashier_discount_limit" name="cashier_discount_limit" type="number" min="0" max="100" value="{{ old('cashier_discount_limit', $settings['cashier_discount_limit']) }}" required>
                    <div class="form-text">Giảm nhiều hơn mức này cần chủ quán thực hiện. Đặt 0 để chỉ chủ quán được giảm giá.</div>
                </div>
                <div>
                    <label class="form-label" for="kds_warn_minutes">Cảnh báo món chờ pha quá (phút)</label>
                    <input class="form-control" id="kds_warn_minutes" name="kds_warn_minutes" type="number" min="1" max="120" value="{{ old('kds_warn_minutes', $settings['kds_warn_minutes']) }}" required>
                </div>
            </div>
        </div>
    </div>
</div>
<div class="mt-4"><button class="btn btn-primary"><i class="bi bi-check-lg me-1"></i> Lưu cấu hình</button></div>
</form>
@endsection
