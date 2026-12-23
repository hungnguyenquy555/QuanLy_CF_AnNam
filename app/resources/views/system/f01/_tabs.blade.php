{{-- Tabs shared by the account pages. Needs: $canManageSecurity --}}
<ul class="nav page-tabs mb-3">
    <li class="nav-item"><a class="nav-link {{ request()->routeIs('f01.index', 'f01.profile') ? 'active' : '' }}" href="{{ route('f01.profile') }}">Hồ sơ</a></li>
    <li class="nav-item"><a class="nav-link {{ request()->routeIs('f01.sessions') ? 'active' : '' }}" href="{{ route('f01.sessions') }}">Thiết bị đang đăng nhập</a></li>
    <li class="nav-item"><a class="nav-link {{ request()->routeIs('f01.login-history') ? 'active' : '' }}" href="{{ route('f01.login-history') }}">Lịch sử đăng nhập</a></li>
    @if($canManageSecurity)
        <li class="nav-item"><a class="nav-link {{ request()->routeIs('f01.security') ? 'active' : '' }}" href="{{ route('f01.security') }}">Khóa và mở khóa tài khoản</a></li>
    @endif
</ul>
