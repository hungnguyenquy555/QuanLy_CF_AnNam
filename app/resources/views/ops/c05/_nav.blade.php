<div class="d-flex flex-wrap gap-2 mb-3">
    <a href="{{ route('c05.index') }}" class="btn btn-sm {{ request()->routeIs('c05.index') || request()->routeIs('c05.show') ? 'btn-primary' : 'btn-outline-secondary' }}">
        <i class="bi bi-building me-1"></i>Danh sách nhà cung cấp
    </a>
    <a href="{{ route('c05.compare') }}" class="btn btn-sm {{ request()->routeIs('c05.compare') ? 'btn-primary' : 'btn-outline-secondary' }}">
        <i class="bi bi-bar-chart-steps me-1"></i>So sánh giá NCC
    </a>
    @if($access['finance'])
        <a href="{{ route('c05.debts') }}" class="btn btn-sm {{ request()->routeIs('c05.debts') ? 'btn-primary' : 'btn-outline-secondary' }}">
            <i class="bi bi-cash-stack me-1"></i>Công nợ &amp; hạn thanh toán
        </a>
    @endif
</div>
