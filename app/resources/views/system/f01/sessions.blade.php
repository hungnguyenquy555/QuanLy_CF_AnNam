@extends('layouts.metis')
@section('title', 'Thiết bị đang đăng nhập · '.$shop['shop_name'])
@section('topbar', 'Tài khoản của tôi')
@section('content')
@php
    $deviceIcons = ['mobile' => 'bi-phone', 'tablet' => 'bi-tablet', 'desktop' => 'bi-laptop'];
    $hasOtherDevices = $sessions->contains(fn ($session) => ! $session->is_current);
@endphp
<x-page-header title="Thiết bị đang đăng nhập" subtitle="Thấy thiết bị lạ thì đăng xuất thiết bị đó rồi đổi mật khẩu ngay.">
    @if($hasOtherDevices)
        <form method="post" action="{{ route('f01.sessions.revoke-others') }}" onsubmit="return confirm('Đăng xuất tài khoản của bạn khỏi mọi thiết bị khác?')">@csrf
            <button class="btn btn-outline-danger"><i class="bi bi-box-arrow-right me-1"></i>Đăng xuất mọi thiết bị khác</button>
        </form>
    @endif
</x-page-header>
@include('system.f01._tabs')

<div class="card">
    <ul class="list-group list-group-flush">
        @forelse($sessions as $session)
            <li class="list-group-item d-flex flex-wrap align-items-center gap-3 py-3">
                <i class="bi {{ $deviceIcons[$session->device_type] ?? 'bi-question-circle' }} fs-4 text-muted"></i>
                <div class="flex-grow-1">
                    <div class="fw-semibold">{{ $session->device_label }}
                        @if($session->is_current)<span class="badge bg-success-subtle text-success-emphasis ms-1">Thiết bị này</span>
                        @elseif($session->is_expired)<span class="badge bg-secondary-subtle text-secondary-emphasis ms-1">Đã hết hạn</span>@endif
                    </div>
                    <div class="small text-muted">Địa chỉ {{ $session->ip_address }} · hoạt động lần cuối {{ $session->last_activity_at->format('H:i d/m/Y') }}</div>
                </div>
                @unless($session->is_current)
                    <form method="post" action="{{ route('f01.sessions.revoke', $session->id) }}">@csrf
                        <button class="btn btn-sm btn-outline-secondary">Đăng xuất</button>
                    </form>
                @endunless
            </li>
        @empty
            <li class="list-group-item"><div class="empty-state compact"><i class="bi bi-phone"></i><span>Chưa ghi nhận thiết bị nào.</span></div></li>
        @endforelse
    </ul>
</div>
@endsection
