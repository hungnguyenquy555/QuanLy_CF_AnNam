<ul class="nav nav-pills mb-3 gap-1">
    @if(\App\Domains\Shared\RbacService::allowed('crm.view'))
    <li class="nav-item"><a class="nav-link {{ request()->routeIs('e02.index') ? 'active' : '' }}" href="{{ route('e02.index') }}">Tổng quan thành viên &amp; điểm</a></li>
    <li class="nav-item"><a class="nav-link" href="{{ route('e02.index') }}#hang-thanh-vien">Hạng thành viên</a></li>
    <li class="nav-item"><a class="nav-link" href="{{ route('e02.index') }}#danh-sach-thanh-vien">Danh sách thành viên</a></li>
    @endif
    @if(\App\Domains\Shared\RbacService::hasAnyRole(['owner', 'manager', 'cashier']))
    <li class="nav-item"><a class="nav-link {{ request()->routeIs('e02.paid-cards') ? 'active' : '' }}" href="{{ route('e02.paid-cards') }}">Thẻ thành viên trả phí</a></li>
    @endif
</ul>
