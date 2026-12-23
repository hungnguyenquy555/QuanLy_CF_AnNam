<ul class="nav nav-pills mb-3 gap-1">
    @if(\App\Domains\Shared\RbacService::allowed('crm.view'))
        <li class="nav-item"><a class="nav-link {{ request()->routeIs('e01.index') ? 'active' : '' }}" href="{{ route('e01.index') }}">Danh sách khách hàng</a></li>
    @endif
    <li class="nav-item"><a class="nav-link {{ request()->routeIs('e01.lookup') ? 'active' : '' }}" href="{{ route('e01.lookup') }}">Tra cứu tại quầy</a></li>
    @if(\App\Domains\Shared\RbacService::allowed('crm.view'))
        <li class="nav-item"><a class="nav-link {{ request()->routeIs('e01.groups.*') ? 'active' : '' }}" href="{{ route('e01.groups.index') }}">Nhóm khách</a></li>
    @endif
    @if(\App\Domains\Shared\RbacService::allowed('crm.merge'))
        <li class="nav-item"><a class="nav-link {{ request()->routeIs('e01.duplicates', 'e01.merge.*') ? 'active' : '' }}" href="{{ route('e01.duplicates') }}">Hồ sơ trùng</a></li>
    @endif
    @if(\App\Domains\Shared\RbacService::allowed('crm.edit'))
        <li class="nav-item"><a class="nav-link {{ request()->routeIs('e01.import.*') ? 'active' : '' }}" href="{{ route('e01.import.form') }}">Nhập từ file</a></li>
    @endif
    @if(\App\Domains\Shared\RbacService::allowed('crm.export'))
        <li class="nav-item"><a class="nav-link" href="{{ route('e01.export', request()->only(['q', 'tier', 'class', 'tag', 'group_id'])) }}">Xuất danh sách</a></li>
    @endif
</ul>
