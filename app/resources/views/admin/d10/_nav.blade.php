<ul class="nav nav-pills mb-3 gap-1">
    <li class="nav-item"><a class="nav-link {{ request()->routeIs('d10.index') ? 'active' : '' }}" href="{{ route('d10.index') }}">Phải thu / Phải trả</a></li>
    <li class="nav-item"><a class="nav-link {{ request()->routeIs('d10.suppliers.*') ? 'active' : '' }}" href="{{ route('d10.suppliers.index') }}">Công nợ nhà cung cấp</a></li>
    <li class="nav-item"><a class="nav-link {{ request()->routeIs('d10.reconciliation') ? 'active' : '' }}" href="{{ route('d10.reconciliation') }}">Đối chiếu công nợ</a></li>
    <li class="nav-item"><a class="nav-link" href="{{ route('d10.export', ['type' => 'balances']) }}">Xuất số dư &amp; tuổi nợ</a></li>
    <li class="nav-item"><a class="nav-link" href="{{ route('d10.export', ['type' => 'payments']) }}">Xuất khoản thanh toán</a></li>
</ul>
