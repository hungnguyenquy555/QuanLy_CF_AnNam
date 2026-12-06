<div class="d-flex flex-wrap gap-2 mb-4">
    <a class="btn btn-sm {{ request()->routeIs('d09.index') ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('d09.index') }}"><i class="bi bi-safe me-1"></i>Quỹ & số dư</a>
    <a class="btn btn-sm {{ request()->routeIs('d09.entries') && request('direction', 'in') === 'in' ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('d09.entries', ['direction' => 'in']) }}"><i class="bi bi-box-arrow-in-down me-1"></i>Tiền vào</a>
    <a class="btn btn-sm {{ request()->routeIs('d09.entries') && request('direction') === 'out' ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('d09.entries', ['direction' => 'out']) }}"><i class="bi bi-box-arrow-up me-1"></i>Tiền ra</a>
    <a class="btn btn-sm {{ request()->routeIs('d09.transfers.*') ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('d09.transfers.index') }}"><i class="bi bi-arrow-left-right me-1"></i>Chuyển quỹ</a>
    <a class="btn btn-sm {{ request()->routeIs('d09.cash.*') ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('d09.cash.index') }}"><i class="bi bi-cash-stack me-1"></i>Kiểm đếm tiền mặt</a>
    <a class="btn btn-sm {{ request()->routeIs('d09.bank.*') ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('d09.bank.index') }}"><i class="bi bi-bank me-1"></i>Đối soát chuyển khoản</a>
    <a class="btn btn-sm {{ request()->routeIs('d09.discrepancies.*') ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('d09.discrepancies.index') }}"><i class="bi bi-exclamation-diamond me-1"></i>Chênh lệch</a>
    <a class="btn btn-sm {{ request()->routeIs('d09.flow.daily') ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('d09.flow.daily') }}"><i class="bi bi-calendar-day me-1"></i>Theo ngày</a>
    <a class="btn btn-sm {{ request()->routeIs('d09.flow.monthly') ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('d09.flow.monthly') }}"><i class="bi bi-calendar3 me-1"></i>Theo tháng</a>
</div>
