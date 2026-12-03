@extends('layouts.metis')
@section('title', 'Xác thực 2 lớp · '.$shop['shop_name'])
@section('topbar', 'Tài khoản')
@section('content')
<div class="mb-4">
    <h1 class="h3 mb-0">Xác thực 2 lớp</h1>
    <p class="text-muted mb-0">Sau khi bật, mỗi lần đăng nhập cần thêm mã 6 số từ ứng dụng xác thực trên điện thoại (Google Authenticator, Microsoft Authenticator, 2FAS…).</p>
</div>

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
    </div>
    @endif
</div>
@endsection
