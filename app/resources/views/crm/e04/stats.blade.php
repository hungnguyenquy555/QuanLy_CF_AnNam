@extends('layouts.metis')
@section('title', 'Thống kê & Lịch sử voucher · '.$shop['shop_name'])
@section('topbar', 'Thống kê voucher')

@section('content')
<x-page-header
    title="Thống kê & thu hồi voucher"
    subtitle="Số mã đã phát, tỷ lệ đã dùng, ai dùng ở đơn nào và các mã chưa dùng sắp hết hạn."
    :back="['url' => route('e04.index'), 'label' => 'Về danh sách voucher']"
/>

<ul class="nav nav-pills mb-3 gap-1">
    <li class="nav-item"><a class="nav-link" href="{{ route('e04.index') }}">Danh sách voucher</a></li>
    @if($canManage)
        <li class="nav-item"><a class="nav-link" href="{{ route('e04.create') }}">Tạo &amp; Phát hành tự động</a></li>
    @endif
    <li class="nav-item"><a class="nav-link active" href="{{ route('e04.stats') }}">Thống kê &amp; Lịch sử</a></li>
    <li class="nav-item"><a class="nav-link" href="{{ route('e04.unused') }}">Chưa dùng / Sắp hết hạn</a></li>
</ul>

<div class="row g-3 mb-4">
    <div class="col-md-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Tổng voucher / Đang hiệu lực</div>
        <div class="h5 mb-0">{{ $summary['total_vouchers'] }} / {{ $summary['active_vouchers'] }}</div>
        <div class="small text-muted">Thu hồi: {{ $summary['revoked_vouchers'] }} · Hết hạn: {{ $summary['expired_vouchers'] }}</div>
    </div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Lượt dùng trong kỳ ({{ \App\Support\VnDate::show($summary['from']) }} → {{ \App\Support\VnDate::show($summary['to']) }})</div>
        <div class="h5 mb-0">{{ $summary['period_redeemed_count'] }}</div>
        <div class="small text-muted">Đang giữ chỗ: {{ $summary['active_held_count'] }}</div>
    </div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Tổng tiền giảm trong kỳ</div>
        <div class="h5 mb-0">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $summary['period_discount_amount']) }}</div>
    </div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Tỷ lệ sử dụng (trên mã có giới hạn)</div>
        <div class="h5 mb-0">{{ $summary['usage_rate_label'] }}</div>
        @if($summary['limited_issued_slots'] > 0)
            <div class="small text-muted">{{ $summary['limited_redeemed_count'] }} / {{ $summary['limited_issued_slots'] }} lượt</div>
        @endif
    </div></div></div>
</div>

<div class="card mb-4">
    <div class="card-header"><h2 class="h6 mb-0">Voucher chưa sử dụng / Sắp hết hạn</h2></div>
    @if($unused->isEmpty())
        <div class="card-body text-center text-muted py-4"><strong>Chưa có dữ liệu</strong></div>
    @else
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th class="ps-3">Mã</th><th>Tên chương trình</th><th>Hết hạn</th><th>Tình trạng</th><th class="pe-3 text-end">Thu hồi nhanh</th></tr></thead>
                <tbody>
                @foreach($unused as $item)
                    <tr>
                        <td class="ps-3"><a href="{{ route('e04.show', $item->id) }}"><code>{{ $item->code }}</code></a></td>
                        <td>{{ $item->name }}</td>
                        <td class="small">{{ \App\Support\VnDate::show($item->expires_at ?? null, 'Không giới hạn') }}</td>
                        <td class="small">
                            @if($item->is_unused)<span class="badge bg-info-subtle text-info-emphasis">Chưa dùng</span>@endif
                            @if($item->is_expiring_soon)<span class="badge bg-warning-subtle text-warning-emphasis">Sắp hết hạn</span>@endif
                        </td>
                        <td class="pe-3 text-end">
                            @if($canManage)
                                <form method="post" action="{{ route('e04.revoke', $item->id) }}" class="d-inline-flex gap-1">
                                    @csrf
                                    <input type="hidden" name="reason" value="Thu hồi nhanh voucher chưa dùng / sắp hết hạn">
                                    <button class="btn btn-sm btn-outline-danger" type="submit">Thu hồi</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

<div class="card">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h2 class="h6 mb-0">Lịch sử sử dụng voucher</h2>
        <form method="get" action="{{ route('e04.stats') }}" class="d-flex flex-wrap gap-2">
            <input class="form-control form-control-sm" type="date" name="from" value="{{ $filters['from'] ?? '' }}">
            <input class="form-control form-control-sm" type="date" name="to" value="{{ $filters['to'] ?? '' }}">
            <input class="form-control form-control-sm" name="code" value="{{ $filters['code'] ?? '' }}" placeholder="Mã voucher">
            <input class="form-control form-control-sm" name="customer_q" value="{{ $filters['customer_q'] ?? '' }}" placeholder="Khách hàng">
            <button class="btn btn-sm btn-outline-primary" type="submit">Lọc</button>
        </form>
    </div>
    @if($history->isEmpty())
        <div class="card-body text-center text-muted py-4"><strong>Chưa có dữ liệu</strong></div>
    @else
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th class="ps-3">Thời điểm</th><th>Mã</th><th>Đơn hàng</th><th>Khách hàng</th><th class="text-end">Số tiền giảm</th><th class="pe-3">Trạng thái</th></tr></thead>
                <tbody>
                @foreach($history as $row)
                    <tr>
                        <td class="ps-3 small">{{ \App\Support\VnDate::show($row->created_at) }}</td>
                        <td><a href="{{ route('e04.show', $row->voucher_id) }}"><code>{{ $row->voucher_code }}</code></a></td>
                        <td>#{{ $row->order_id }} {{ $row->order_code ? '('.$row->order_code.')' : '' }}</td>
                        <td>{{ $row->customer_name ?? 'Khách lẻ' }}</td>
                        <td class="text-end">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $row->discount_amount) }}</td>
                        <td class="pe-3 small">{{ $row->redemption_status_label }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
