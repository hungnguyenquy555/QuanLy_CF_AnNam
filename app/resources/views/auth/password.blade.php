@extends('layouts.metis')
@section('title', 'Đổi mật khẩu · '.$shop['shop_name'])
@section('topbar', 'Tài khoản')
@section('content')
<div class="mb-4">
    <h1 class="h3 mb-0">Đổi mật khẩu</h1>
    <p class="text-muted mb-0">Nên đổi mật khẩu ban đầu trước khi sử dụng tại quán.</p>
</div>
<div class="card" style="max-width:520px">
    <div class="card-body">
        <form method="post" action="/account/password">
            @csrf
            <div class="mb-3">
                <label class="form-label" for="current_password">Mật khẩu hiện tại</label>
                <input class="form-control" type="password" id="current_password" name="current_password" autocomplete="current-password" required>
            </div>
            <div class="mb-3">
                <label class="form-label" for="password">Mật khẩu mới</label>
                <input class="form-control" type="password" id="password" name="password" minlength="12" autocomplete="new-password" required>
                <div class="form-text">Ít nhất 12 ký tự.</div>
            </div>
            <div class="mb-4">
                <label class="form-label" for="password_confirmation">Nhập lại mật khẩu mới</label>
                <input class="form-control" type="password" id="password_confirmation" name="password_confirmation" minlength="12" autocomplete="new-password" required>
            </div>
            <button class="btn btn-primary"><i class="bi bi-key me-1"></i> Đổi mật khẩu</button>
        </form>
    </div>
</div>
@endsection
