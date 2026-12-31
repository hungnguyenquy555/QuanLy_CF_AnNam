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
                <hr>
                <div class="fw-semibold mb-2"><i class="bi bi-person-badge me-1"></i>Thẻ thành viên trả phí</div>
                <div class="row g-2 mb-3">
                    <div class="col-4"><label class="form-label small" for="member_card_price">Giá thẻ (₫)</label><input class="form-control" id="member_card_price" name="member_card_price" type="number" min="0" value="{{ old('member_card_price', $settings['member_card_price']) }}" required></div>
                    <div class="col-4"><label class="form-label small" for="member_card_days">Hiệu lực (ngày)</label><input class="form-control" id="member_card_days" name="member_card_days" type="number" min="1" max="3650" value="{{ old('member_card_days', $settings['member_card_days']) }}" required></div>
                    <div class="col-4"><label class="form-label small" for="member_card_daily_discount">Giảm mỗi ngày (₫)</label><input class="form-control" id="member_card_daily_discount" name="member_card_daily_discount" type="number" min="0" value="{{ old('member_card_daily_discount', $settings['member_card_daily_discount']) }}" required></div>
                </div>
                <div class="fw-semibold mb-2"><i class="bi bi-qr-code-scan me-1"></i>Chấm công bằng mã QR</div>
                <div class="mb-2">
                    <label class="form-label small" for="attendance_qr_seconds">Mã QR đổi sau (giây)</label>
                    <input class="form-control" id="attendance_qr_seconds" name="attendance_qr_seconds" type="number" min="15" max="600" value="{{ old('attendance_qr_seconds', $settings['attendance_qr_seconds']) }}" required>
                </div>
                <div>
                    <label class="form-label small" for="attendance_allowed_ips">Chỉ nhận báo danh từ mạng quán (IP)</label>
                    <input class="form-control" id="attendance_allowed_ips" name="attendance_allowed_ips" maxlength="300" placeholder="Ví dụ: 192.168.1." value="{{ old('attendance_allowed_ips', $settings['attendance_allowed_ips']) }}">
                    <div class="form-text">Để trống thì không kiểm tra mạng. Ghi đầu dải IP Wi-Fi quán (kết thúc bằng dấu chấm), nhiều dải cách nhau dấu phẩy.</div>
                </div>
                <hr>
                <div class="fw-semibold mb-2"><i class="bi bi-envelope-check me-1"></i>Xác thực email nhân viên</div>
                <input type="hidden" name="require_staff_email_verification" value="0">
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" role="switch" id="require_staff_email_verification" name="require_staff_email_verification" value="1" @checked(old('require_staff_email_verification', $settings['require_staff_email_verification']) === '1')>
                    <label class="form-check-label" for="require_staff_email_verification">Thu ngân và pha chế phải xác thực email trước khi đăng nhập</label>
                </div>
                <div class="form-text">Chỉ có hiệu lực khi đã có <a href="#mailbox">hộp thư gửi mã</a>. Nhân viên chưa xác thực sẽ nhận link qua email khi đăng nhập.</div>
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

@include('admin.partials.brand-card')
@include('admin.partials.printer-card')

<div class="card mt-4" id="mailbox">
    <div class="card-header d-flex justify-content-between align-items-center gap-2">
        <h2 class="h6 mb-0"><i class="bi bi-envelope-at me-2"></i>Hộp thư gửi mã (Gmail của quán)</h2>
        @if($mailbox['ready'])
            <span class="badge bg-success-subtle text-success-emphasis"><i class="bi bi-check-circle me-1"></i>Đang gửi được email</span>
        @else
            <span class="badge bg-warning-subtle text-warning-emphasis"><i class="bi bi-exclamation-triangle me-1"></i>Chưa gửi được email</span>
        @endif
    </div>
    <div class="card-body">
        <p class="small text-muted mb-3">Máy chủ dùng <strong>một hộp Gmail của quán</strong> để gửi mã đăng nhập 2 lớp và link xác thực email cho nhân viên. Người nhận là email riêng của từng người, không cần là Gmail này. Miễn phí, không cần đăng ký brandname.</p>
        @if($mailbox['address'])
            <div class="alert alert-success small py-2 mb-3"><i class="bi bi-envelope-check me-1"></i>Đang gửi từ <strong>{{ $mailbox['address'] }}</strong>. Mật khẩu ứng dụng của Gmail này đã lưu (mã hóa, không hiển thị lại). Muốn đổi sang Gmail khác thì nhập lại cả 3 ô bên dưới.</div>
        @elseif($mailbox['ready'])
            <div class="small mb-3">Đang dùng hộp thư cấu hình trên máy chủ (<strong>{{ $mailbox['serverFrom'] }}</strong>).</div>
        @endif
        <div class="row g-4">
            <div class="col-lg-7">
                <form method="post" action="{{ route('admin.settings.mailbox') }}" autocomplete="off">@csrf
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="mail_address"><span class="badge text-bg-secondary me-1">1</span>Gmail của quán dùng để GỬI thư</label>
                        <input class="form-control" id="mail_address" name="mail_address" type="email" placeholder="tenquan@gmail.com" value="{{ old('mail_address', $mailbox['address']) }}" required>
                        <div class="form-text">Hộp thư mà quán sở hữu. Thư mã xác thực sẽ hiện người gửi là địa chỉ này.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="mail_app_password"><span class="badge text-bg-secondary me-1">2</span>Mật khẩu ứng dụng của Gmail <span class="text-primary" data-mail-owner>{{ old('mail_address', $mailbox['address']) ?: 'ở ô 1' }}</span></label>
                        <div class="input-group">
                            <input class="form-control" id="mail_app_password" name="mail_app_password" type="password" autocomplete="new-password" data-lpignore="true" placeholder="abcd efgh ijkl mnop" aria-describedby="mail_app_password_help" required>
                            <button class="btn btn-outline-secondary" type="button" data-show-secret="mail_app_password" aria-label="Hiện mật khẩu ô 2"><i class="bi bi-eye"></i></button>
                        </div>
                        <div class="form-text" id="mail_app_password_help">
                            16 chữ cái do <strong>Google</strong> tạo cho đúng Gmail ở ô 1. Người giữ Gmail đó đăng nhập <strong data-mail-owner>{{ old('mail_address', $mailbox['address']) ?: 'Gmail ở ô 1' }}</strong> rồi mở
                            <a href="https://myaccount.google.com/apppasswords" target="_blank" rel="noopener noreferrer">myaccount.google.com/apppasswords</a> để tạo.
                            <br><i class="bi bi-x-circle text-danger"></i> Không phải mật khẩu đăng nhập Gmail. <i class="bi bi-x-circle text-danger ms-1"></i> Không phải mật khẩu đăng nhập {{ $shop['shop_name'] }}. <i class="bi bi-x-circle text-danger ms-1"></i> Không phải của Gmail người nhận.
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="mailbox_current_password"><span class="badge text-bg-secondary me-1">3</span>Mật khẩu đăng nhập {{ $shop['shop_name'] }} của bạn</label>
                        <div class="input-group">
                            <input class="form-control" id="mailbox_current_password" name="mailbox_current_password" type="password" autocomplete="new-password" data-lpignore="true" required>
                            <button class="btn btn-outline-secondary" type="button" data-show-secret="mailbox_current_password" aria-label="Hiện mật khẩu ô 3"><i class="bi bi-eye"></i></button>
                        </div>
                        <div class="form-text">Mật khẩu bạn dùng để đăng nhập trang này bằng <strong>{{ auth()->user()->email }}</strong>, để xác nhận đúng chủ quán đang đổi cấu hình.</div>
                    </div>
                    <button class="btn btn-primary"><i class="bi bi-save me-1"></i>Lưu và gửi thư thử đến {{ auth()->user()->email }}</button>
                </form>
                <details class="small mt-3">
                    <summary class="fw-semibold">Cách tạo mật khẩu ứng dụng (làm trên Gmail ở ô 1)</summary>
                    <ol class="mt-2 mb-0 ps-3">
                        <li>Trên điện thoại hoặc máy tính, đăng nhập Google bằng <strong data-mail-owner>{{ old('mail_address', $mailbox['address']) ?: 'Gmail ở ô 1' }}</strong> (đúng Gmail của quán, không phải Gmail cá nhân khác).</li>
                        <li>Vào <a href="https://myaccount.google.com/security" target="_blank" rel="noopener noreferrer">Tài khoản Google › Bảo mật</a>, bật <strong>Xác minh 2 bước</strong> nếu chưa bật. Google chỉ cho tạo mật khẩu ứng dụng khi đã bật bước này.</li>
                        <li>Mở <a href="https://myaccount.google.com/apppasswords" target="_blank" rel="noopener noreferrer">myaccount.google.com/apppasswords</a>, đặt tên "{{ $shop['shop_name'] }}", bấm <strong>Tạo</strong>.</li>
                        <li>Google hiện 16 chữ cái trong khung vàng: chép và dán vào ô 2. Khoảng trắng giữa các nhóm không sao, hệ thống tự bỏ.</li>
                        <li>Mật khẩu này chỉ hiện một lần. Nếu quên, xóa nó trên trang Google rồi tạo cái mới.</li>
                    </ol>
                </details>
            </div>
            <div class="col-lg-5">
                <div class="border rounded-3 p-3 small mb-3 bg-body-tertiary">
                    <div class="fw-semibold mb-2">Thư đi như thế nào?</div>
                    <div class="d-flex align-items-center flex-wrap gap-2">
                        <span class="badge text-bg-light border text-wrap text-start">Gửi từ<br><strong data-mail-owner>{{ old('mail_address', $mailbox['address']) ?: 'Gmail ở ô 1' }}</strong></span>
                        <i class="bi bi-arrow-right"></i>
                        <span class="badge text-bg-light border text-wrap text-start">Đến<br><strong>email của từng nhân viên / chủ quán</strong></span>
                    </div>
                    <div class="text-muted mt-2">Chỉ Gmail gửi cần mật khẩu ứng dụng. Người nhận dùng email nào cũng được (Gmail, Yahoo, Outlook…).</div>
                </div>
                <form method="post" action="{{ route('admin.settings.mailbox.test') }}">@csrf
                    <label class="form-label small fw-semibold" for="test_email">Gửi thư thử đến (người nhận)</label>
                    <div class="input-group">
                        <input class="form-control" id="test_email" name="test_email" type="email" value="{{ old('test_email') }}" placeholder="email nhân viên" required>
                        <button class="btn btn-outline-primary" @disabled(! $mailbox['ready'])>Gửi thử</button>
                    </div>
                    <div class="form-text">Chỉ cần địa chỉ người nhận, không cần mật khẩu của email này.@unless($mailbox['ready']) Lưu Gmail gửi ở bên trái trước thì nút mới bấm được.@endunless</div>
                </form>
                @if($mailbox['address'])
                    <form method="post" action="{{ route('admin.settings.mailbox.clear') }}" class="mt-3" onsubmit="return confirm('Xóa Gmail gửi mã đã lưu? Sau đó máy chủ không gửi được mã qua email nữa cho tới khi lưu lại.')">@csrf
                        <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash me-1"></i>Xóa hộp thư đã lưu</button>
                    </form>
                @endif
            </div>
        </div>
        <script>
            document.querySelectorAll('[data-show-secret]').forEach((button) => button.addEventListener('click', () => {
                const field = document.getElementById(button.dataset.showSecret);
                const show = field.type === 'password';
                field.type = show ? 'text' : 'password';
                button.querySelector('i').className = show ? 'bi bi-eye-slash' : 'bi bi-eye';
            }));
            document.getElementById('mail_address')?.addEventListener('input', (event) => {
                const value = event.target.value.trim();
                document.querySelectorAll('[data-mail-owner]').forEach((node) => { node.textContent = value || 'Gmail ở ô 1'; });
            });
        </script>
    </div>
</div>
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
{{-- The software itself and who to call about it (config/product.php), not the shop. --}}
<p class="small text-muted mt-4 mb-0" id="phien-ban">{{ config('product.name') ?: 'Phần mềm quản lý quán' }} · bản {{ config('product.version') }}@if(config('product.support_phone')) · Hỗ trợ: {{ config('product.support_phone') }}@endif @if(config('product.support_url')) · <a href="{{ config('product.support_url') }}" target="_blank" rel="noopener">Trang hỗ trợ</a>@endif</p>

@endsection
