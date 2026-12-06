<ul class="nav page-tabs mb-3">
    @php
        $tabs = [
            'c06.index' => ['bi-bag-check', 'Đơn mua hàng'],
            'c06.requests.index' => ['bi-clipboard-plus', 'Yêu cầu mua & đề xuất nhập'],
            'c06.returns.index' => ['bi-arrow-return-left', 'Trả hàng NCC'],
        ];
        if (! empty($canViewFinance)) {
            $tabs['c06.debts.index'] = ['bi-cash-stack', 'Công nợ & thanh toán NCC'];
        }
    @endphp
    @foreach($tabs as $routeName => [$icon, $label])
        <li class="nav-item">
            <a class="nav-link {{ request()->routeIs($routeName) || ($routeName === 'c06.index' && request()->routeIs('c06.orders.*')) || ($routeName === 'c06.requests.index' && request()->routeIs('c06.suggestions')) ? 'active' : '' }}"
               href="{{ route($routeName) }}">
                <i class="bi {{ $icon }} me-1"></i>{{ $label }}
            </a>
        </li>
    @endforeach
</ul>
