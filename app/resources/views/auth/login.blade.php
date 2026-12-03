@extends('layouts.cafe')
@section('title', 'Đăng nhập · An Nam Cafe')
@section('content')
<div style="max-width:430px;margin:7vh auto" class="card">
    <span class="pill">Hệ thống vận hành</span>
    <h1 style="margin-top:14px">Chào mừng trở lại</h1>
    <p class="muted">Đăng nhập bằng tài khoản nhân viên được chủ quán cấp.</p>
    <form method="post" action="/login" class="stack">
        @csrf
        <label>Email <input type="email" name="email" value="{{ old('email') }}" autocomplete="username" required></label>
        <label>Mật khẩu <input type="password" name="password" autocomplete="current-password" required></label>
        <button>Đăng nhập</button>
    </form>
</div>
@endsection
