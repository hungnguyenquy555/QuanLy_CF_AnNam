@extends('layouts.metis')
@section('title', 'Xác thực 2 lớp · '.$shop['shop_name'])
@section('topbar', 'Tài khoản')
@section('content')
<x-page-header title="Xác thực 2 lớp" subtitle="Chọn cách nhận mã: email hoặc ứng dụng xác thực. Cả hai đều miễn phí." />

@if(session('recovery_codes'))
<div class="card border-warning mb-4" style="max-width:640px">
    <div class="card-header bg-warning-subtle"><h2 class="h6 mb-0"><i class="bi bi-life-preserver me-2"></i>Mã khôi phục — chỉ hiển thị một lần</h2></div>
    <div class="card-body">
        <p class="small text-muted">Dùng một mã khi mất điện thoại. In ra hoặc chép vào nơi an toàn, không lưu trong máy dùng chung tại quầy.</p>
        <div class="row row-cols-2 g-2 font-monospace">
            @foreach(session('recovery_codes') as $code)<div class="col"><span class="d-block border rounded px-2 py-1 text-center">{{ $code }}</span></div>@endforeach
        </div>
    </div>
</div>
@endif

<div class="card" style="max-width:640px">
    @if($user->two_factor_confirmed_at)
    <div class="card-body">
        <p class="mb-2"><span class="badge bg-success-subtle text-success-emphasis fs-6"><i class="bi bi-shield-check me-1"></i>Đang bật</span> từ {{ $user->two_factor_confirmed_at->format('d/m/Y H:i') }}</p>
        <p class="text-muted small">Còn {{ $remainingCodes }} mã khôi phục chưa dùng.</p>
        <hr>
        <h2 class="h6">Tắt xác thực 2 lớp</h2>
        <form method="post" action="{{ route('account.two-factor.disable') }}" class="row g-2" onsubmit="return confirm('Tắt xác thực 2 lớp? Tài khoản sẽ chỉ còn bảo vệ bằng mật khẩu.')">@csrf
            <div class="col-md-6"><input class="form-control" type="password" name="current_password" autocomplete="current-password" required placeholder="Mật khẩu hiện tại" aria-label="Mật khẩu hiện tại"></div>
            <div class="col-md-6"><input class="form-control" name="code" inputmode="numeric" autocomplete="one-time-code" required placeholder="Mã 6 số hoặc mã khôi phục" aria-label="Mã xác thực"></div>
            <div class="col-12"><button class="btn btn-outline-danger">Tắt xác thực 2 lớp</button></div>
        </form>
    </div>
    @else
    <div class="card-body">
        <details><summary class="fw-semibold mb-3">Ứng dụng xác thực (tùy chọn)</summary>
        <ol class="small ps-3">
            <li>Mở ứng dụng xác thực trên điện thoại và quét mã QR bên dưới.</li>
            <li>Nếu không quét được, nhập khóa thủ công.</li>
            <li>Nhập mã 6 số đang hiển thị trong ứng dụng để xác nhận.</li>
        </ol>
        <div class="d-flex flex-column flex-sm-row gap-3 align-items-sm-center mb-3">
            <div class="bg-white p-2 border rounded" style="width:236px">{!! $qrSvg !!}</div>
            <div>
                <div class="small text-muted">Khóa thủ công</div>
                <code class="fs-6 text-break">{{ trim(chunk_split($secret, 4, ' ')) }}</code>
            </div>
        </div>
        <form method="post" action="{{ route('account.two-factor.enable') }}" class="row g-2 align-items-end">@csrf
            <div class="col-sm-6">
                <label class="form-label" for="code">Mã 6 số</label>
                <input class="form-control form-control-lg" id="code" name="code" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" autocomplete="one-time-code" required>
            </div>
            <div class="col-sm-6"><button class="btn btn-primary btn-lg w-100"><i class="bi bi-shield-check me-1"></i> Bật xác thực 2 lớp</button></div>
        </form>
        </details>
    </div>
    @endif
</div>
<div class="card mt-4" style="max-width:640px">
    <div class="card-body">
        <h2 class="h5">Nhận mã qua email <span class="badge bg-success-subtle text-success-emphasis align-middle">Miễn phí</span></h2>
        <p class="text-muted small">Mỗi lần đăng nhập, bấm gửi mã rồi mở email (Gmail) trên điện thoại để lấy mã 6 số. Không tốn phí, không cần đăng ký brandname.</p>
        @if($user->two_factor_email_verified_at)
            <p class="mb-3"><span class="badge bg-success-subtle text-success-emphasis">Đã xác nhận</span> {{ $user->two_factor_email }}</p>
        @endif
        @if(!$emailConfigured)
            <div class="alert alert-warning small">Máy chủ chưa có hộp thư gửi mã. Chạy <code>CAU-HINH-OTP.bat</code>, chọn Gmail và nhập mật khẩu ứng dụng của Gmail.</div>
        @endif
        <form method="post" action="{{ route('account.two-factor.email') }}" class="row g-2 mb-3">@csrf
            <div class="col-12"><label class="form-label" for="otp-email">Email nhận mã</label><input class="form-control" id="otp-email" name="otp_email" type="email" autocomplete="email" placeholder="ten@gmail.com" value="{{ old('otp_email', $user->two_factor_email) }}" required></div>
            <div class="col-sm-6"><input class="form-control" type="password" name="current_password" autocomplete="current-password" required placeholder="Mật khẩu hiện tại" aria-label="Mật khẩu hiện tại"></div>
            @if($user->two_factor_confirmed_at)<div class="col-sm-6"><input class="form-control" name="code" required placeholder="Mã hiện có hoặc mã khôi phục" aria-label="Mã xác thực hiện có"></div>@endif
            <div class="col-12"><button class="btn btn-primary" @disabled(!$emailConfigured)>Gửi mã xác nhận</button></div>
        </form>
        @if(session('two_factor.email_pending'))
            <form method="post" action="{{ route('account.two-factor.email.verify') }}" class="row g-2 mb-3">@csrf
                <div class="col-12"><label class="form-label" for="email-verify-code">Mã vừa gửi đến {{ session('two_factor.email_pending.email') }}</label></div>
                <div class="col-sm-6"><input class="form-control" id="email-verify-code" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required></div>
                <div class="col-sm-6"><button class="btn btn-outline-primary w-100">Xác nhận email</button></div>
            </form>
        @endif
        @if($user->two_factor_email_verified_at && $user->two_factor_secret)
            <form method="post" action="{{ route('account.two-factor.email.remove') }}" class="row g-2">@csrf
                <div class="col-sm-6"><input class="form-control" type="password" name="current_password" autocomplete="current-password" required placeholder="Mật khẩu hiện tại" aria-label="Mật khẩu hiện tại"></div>
                <div class="col-sm-6"><input class="form-control" name="code" required placeholder="Mã ứng dụng hoặc mã khôi phục" aria-label="Mã ứng dụng hoặc mã khôi phục"></div>
                <div class="col-12"><button class="btn btn-outline-danger">Tắt nhận mã qua email</button></div>
            </form>
        @endif
    </div>
</div>
@endsection
