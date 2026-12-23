@extends('layouts.metis')
@section('title', 'Thông báo · '.$shop['shop_name'])
@section('topbar', 'Thông báo')
@section('content')
<x-page-header title="Thông báo" subtitle="Chỉ có việc liên quan đến bạn. Việc đã có người xử lý sẽ tự chuyển sang đã đọc.">
    @if($unreadCount > 0)
        <form method="post" action="{{ route('f03.read-all') }}">@csrf
            <button class="btn btn-outline-primary"><i class="bi bi-check2-all me-1"></i>Đánh dấu đã đọc hết</button>
        </form>
    @endif
    @if($isOwner)
        <a class="btn btn-outline-secondary" href="{{ route('f03.settings') }}"><i class="bi bi-sliders me-1"></i>Cài đặt thông báo</a>
    @endif
</x-page-header>

<ul class="nav nav-pills gap-2 mb-3">
    <li class="nav-item"><a class="nav-link {{ $onlyUnread ? 'active' : '' }}" href="{{ route('f03.index', ['show' => 'unread']) }}">Chưa đọc @if($unreadCount > 0)<span class="badge text-bg-danger ms-1">{{ $unreadCount }}</span>@endif</a></li>
    <li class="nav-item"><a class="nav-link {{ $onlyUnread ? '' : 'active' }}" href="{{ route('f03.index', ['show' => 'all']) }}">Tất cả</a></li>
</ul>

@forelse($notifications->groupBy('day') as $day => $ofDay)
    <h2 class="h6 text-muted mt-3 mb-2">{{ $day }}</h2>
    <div class="card notify-card">
        @foreach($ofDay as $notification)
            <form method="post" action="{{ route('f03.open', $notification->id) }}">@csrf
                <button class="notify-item {{ $notification->is_unread && ! $onlyUnread ? 'is-unread' : '' }}">
                    <span class="notify-icon bg-{{ $notification->color }}-subtle text-{{ $notification->color }}-emphasis" aria-hidden="true"><i class="bi {{ $notification->icon }}"></i></span>
                    <span class="notify-text">
                        <strong>{{ $notification->title }}</strong>
                        <span>{{ $notification->message }}</span>
                        <small>{{ $notification->when }} · {{ $notification->kind }}@if($notification->is_resolved) · <i class="bi bi-check2" aria-hidden="true"></i> Đã xử lý @endif</small>
                    </span>
                    @if($notification->is_unread)<span class="visually-hidden">Chưa đọc</span>@endif
                </button>
            </form>
        @endforeach
    </div>
@empty
    <div class="card"><div class="empty-state"><i class="bi bi-bell-slash"></i><span>{{ $onlyUnread ? 'Bạn đã đọc hết thông báo.' : 'Chưa có thông báo nào.' }}</span></div></div>
@endforelse

<div class="mt-3">{{ $notifications->links() }}</div>
@endsection
