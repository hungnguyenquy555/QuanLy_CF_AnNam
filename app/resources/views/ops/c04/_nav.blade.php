<ul class="nav page-tabs mb-3">
    @foreach([
        'c04.index' => ['bi-box-seam', 'Tồn kho & cảnh báo'],
        'c04.documents.index' => ['bi-file-earmark-text', 'Phiếu kho'],
        'c04.stocktakes.index' => ['bi-clipboard-check', 'Kiểm kê & điều chỉnh'],
        'c04.movements' => ['bi-clock-history', 'Lịch sử nhập xuất'],
        'c04.reports' => ['bi-graph-up', 'Thống kê & sản xuất'],
        'c04.warehouses.index' => ['bi-building', 'Danh sách kho'],
    ] as $routeName => [$icon, $label])
        <li class="nav-item">
            <a class="nav-link {{ request()->routeIs($routeName) ? 'active' : '' }}" href="{{ route($routeName) }}">
                <i class="bi {{ $icon }} me-1"></i>{{ $label }}
            </a>
        </li>
    @endforeach
</ul>
@if($errors->any())
    <div class="alert alert-danger">
        @foreach($errors->all() as $error)
            <div>{{ $error }}</div>
        @endforeach
    </div>
@endif
