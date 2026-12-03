@extends('layouts.metis')
@section('title', 'Cấu hình quán · '.$shop['shop_name'])
@section('topbar', 'Cấu hình quán')
@section('content')
<x-page-header title="Cấu hình quán" subtitle="Thông tin hiện trên menu QR, phiếu in và các quy định vận hành." />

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
                @php $currentBin = old('bank_bin', $settings['bank_bin'] ?: (array_search($settings['bank_name'], \App\Support\VietQr::BANKS, true) ?: '')); @endphp
                <div class="mb-3"><label class="form-label" for="bank_bin">Ngân hàng</label>
                    <select class="form-select" id="bank_bin" name="bank_bin">
                        <option value="">Chưa chọn</option>
                        @foreach(\App\Support\VietQr::BANKS as $bin => $bankLabel)<option value="{{ $bin }}" @selected((string) $currentBin === (string) $bin)>{{ $bankLabel }}</option>@endforeach
                    </select>
                    <div class="form-text">Chọn ngân hàng và nhập số tài khoản để máy thu ngân tự tạo mã VietQR có sẵn số tiền khi khách chuyển khoản.</div>
                </div>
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

@php
    $base = $network['base'];
    $sourceLabels = [
        'custom' => 'Địa chỉ tự đặt',
        'domain' => 'Tên miền trong APP_URL',
        'lan_ip' => 'Tự động · IP máy trong mạng nội bộ',
        'app_url' => 'Theo APP_URL',
    ];
    $mode = old('qr_base_mode', $settings['qr_base_mode']);
    $current = $network['current'];
@endphp
<div class="card mt-4" id="network">
    <div class="card-header d-flex justify-content-between align-items-center gap-2">
        <h2 class="h6 mb-0"><i class="bi bi-wifi me-2"></i>Mạng nội bộ & mã QR</h2>
        <span class="badge {{ $base['reachable'] ? 'text-bg-success' : 'text-bg-warning' }}">{{ $base['reachable'] ? 'Điện thoại mở được' : 'Chỉ máy này mở được' }}</span>
    </div>
    <div class="card-body">
        <div class="net-layout">
            <div class="min-w-0">
                <div class="net-target {{ $base['reachable'] ? '' : 'is-warn' }}">
                    <span class="net-target-label">Mã QR bàn và link nhân viên đang mở tại</span>
                    <strong class="net-target-url">{{ $base['url'] }}</strong>
                    <span class="net-target-source"><i class="bi bi-{{ $base['source'] === 'lan_ip' ? 'magic' : 'link-45deg' }} me-1"></i>{{ $sourceLabels[$base['source']] }}</span>
                </div>
                @unless($base['reachable'])
                <div class="alert alert-warning small mt-3 mb-0">
                    Địa chỉ này chỉ mở được trên chính máy chủ, điện thoại quét mã QR sẽ báo lỗi.
                    Hãy chạy <code>scripts/start-lan.sh</code> để lưu IP máy, hoặc chọn <strong>Tự đặt địa chỉ</strong> bên dưới.
                </div>
                @endunless

                <dl class="net-facts">
                    <dt>IP máy trong mạng nội bộ</dt>
                    <dd>
                        @if($network['lanIp'])<code>{{ $network['lanIp'] }}</code>@else<span class="text-body-secondary">Chưa biết</span>@endif
                        <small>
                            @if($network['savedIp'] !== '' && $network['savedIp'] === $network['lanIp']) Lưu bởi <code>scripts/start-lan.sh</code> (HOST_LAN_IP trong app/.env)
                            @elseif($network['inDocker']) Đang chạy trong Docker nên không tự dò được, hãy chạy <code>scripts/start-lan.sh</code>
                            @else Tự dò trên máy này @endif
                        </small>
                    </dd>
                    <dt>Cổng</dt><dd><code>{{ $network['port'] }}</code></dd>
                    <dt>APP_URL</dt><dd><code>{{ $network['appUrl'] }}</code></dd>
                    <dt>Trang này đang mở qua</dt>
                    <dd><code>{{ $current['url'] }}</code> <small>{{ $current['is_lan'] ? 'Mạng nội bộ' : (\App\Support\ShopNetwork::isLoopback($current['host']) ? 'Chính máy chủ' : 'Tên miền') }}</small></dd>
                    <dt>Cách chạy</dt><dd>{{ $network['inDocker'] ? 'Docker trên máy quán' : 'Chạy trực tiếp' }}</dd>
                </dl>

                <fieldset class="net-mode">
                    <legend class="form-label fw-semibold">Mã QR trỏ tới đâu</legend>
                    <label class="net-option">
                        <input class="form-check-input" type="radio" name="qr_base_mode" value="auto" @checked($mode !== 'custom')>
                        <span><strong>Tự động (khuyên dùng)</strong><small>Chạy ở máy quán thì dùng IP máy trong mạng nội bộ để điện thoại cùng Wi-Fi mở được; khi đưa lên tên miền thật thì dùng APP_URL.</small></span>
                    </label>
                    <label class="net-option">
                        <input class="form-check-input" type="radio" name="qr_base_mode" value="custom" @checked($mode === 'custom')>
                        <span><strong>Tự đặt địa chỉ</strong><small>Dùng khi có tên miền riêng hoặc IP cố định khác.</small></span>
                    </label>
                    <div class="net-custom">
                        <input class="form-control @error('qr_base_url') is-invalid @enderror" id="qr_base_url" name="qr_base_url" maxlength="200" inputmode="url" value="{{ old('qr_base_url', $settings['qr_base_url']) }}" placeholder="http://192.168.1.10:8000" aria-label="Địa chỉ tự đặt">
                        @error('qr_base_url')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        @if($current['is_lan'] && $current['url'] !== $base['url'])
                        <button class="btn btn-sm btn-outline-secondary mt-2" type="button" data-use-address="{{ $current['url'] }}"><i class="bi bi-arrow-down-short me-1"></i>Dùng địa chỉ đang mở: {{ $current['url'] }}</button>
                        @endif
                    </div>
                </fieldset>
            </div>

            <aside class="net-phone">
                <img src="data:image/svg+xml;base64,{{ base64_encode($network['loginQr']) }}" width="180" height="180" alt="Mã QR đăng nhập cho nhân viên">
                <strong>Nhân viên quét để đăng nhập</strong>
                <a class="small text-break" href="{{ $network['loginUrl'] }}" target="_blank">{{ $network['loginUrl'] }}</a>
                <ul class="net-tips">
                    <li>Điện thoại bắt <strong>cùng Wi-Fi</strong> với máy quán (không dùng Wi-Fi khách).</li>
                    <li>Đặt IP cố định cho máy quán trên router để mã QR đã in không bị hỏng.</li>
                    <li>Đổi địa chỉ thì vào <a href="{{ route('admin.tables') }}">Bàn & mã QR</a> tải và in lại thẻ.</li>
                </ul>
            </aside>
        </div>
    </div>
</div>

<div class="mt-4"><button class="btn btn-primary"><i class="bi bi-check-lg me-1"></i> Lưu cấu hình</button></div>
</form>
@push('head')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const custom = document.querySelector('.net-custom');
    const sync = () => { custom.hidden = document.querySelector('input[name="qr_base_mode"]:checked')?.value !== 'custom'; };
    document.querySelectorAll('input[name="qr_base_mode"]').forEach((radio) => radio.addEventListener('change', sync));
    document.querySelector('[data-use-address]')?.addEventListener('click', (event) => {
        document.querySelector('input[name="qr_base_mode"][value="custom"]').checked = true;
        document.getElementById('qr_base_url').value = event.currentTarget.dataset.useAddress;
        sync();
        document.getElementById('qr_base_url').focus();
    });
    sync();
});
</script>
@endpush
@endsection
