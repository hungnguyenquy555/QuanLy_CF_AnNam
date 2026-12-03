@extends('layouts.cafe')
@section('title', 'Đổi mật khẩu · An Nam Cafe')
@section('content')
<div class="card" style="max-width:500px;margin:4vh auto">
    <h1>Đổi mật khẩu</h1>
    <p class="muted">Nên đổi mật khẩu ban đầu trước khi sử dụng tại quán.</p>
    <form method="post" action="/account/password" class="stack">
        @csrf
        <label>Mật khẩu hiện tại <input type="password" name="current_password" autocomplete="current-password" required></label>
        <label>Mật khẩu mới (ít nhất 12 ký tự) <input type="password" name="password" minlength="12" autocomplete="new-password" required></label>
        <label>Nhập lại mật khẩu mới <input type="password" name="password_confirmation" minlength="12" autocomplete="new-password" required></label>
        <button>Đổi mật khẩu</button>
    </form>
</div>
@endsection
