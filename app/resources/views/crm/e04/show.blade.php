@extends('layouts.metis')
@section('title', 'Voucher '.$voucher->code.' · '.$shop['shop_name'])
@section('topbar', 'Chi tiết voucher')

@section('content')
<x-page-header
    :title="'Voucher '.$voucher->code"
    :subtitle="$voucher->name.' · '.$voucher->status_label"
    :back="['url' => route('e04.index'), 'label' => 'Về danh sách voucher']"
/>

<ul class="nav nav-pills mb-3 gap-1">
    <li class="nav-item"><a class="nav-link" href="{{ route('e04.index') }}">Danh sách voucher</a></li>
    @if($canManage)
        <li class="nav-item"><a class="nav-link" href="{{ route('e04.create') }}">Tạo &amp; Phát hành tự động</a></li>
    @endif
    <li class="nav-item"><a class="nav-link" href="{{ route('e04.stats') }}">Thống kê &amp; Lịch sử</a></li>
    <li class="nav-item"><a class="nav-link" href="{{ route('e04.unused') }}">Chưa dùng / Sắp hết hạn</a></li>
</ul>

<div class="row g-3 mb-4">
    <div class="col-md-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Giá trị ưu đãi</div>
        <div class="h5 mb-0">
            @if($voucher->type === 'percent')
                {{ $voucher->value }}%
                @if($voucher->max_discount)<div class="small text-muted fw-normal">Trần {{ \App\Domains\Shared\MoneyService::formatVnd((int) $voucher->max_discount) }}</div>@endif
            @else
                {{ \App\Domains\Shared\MoneyService::formatVnd((int) $voucher->value) }}
            @endif
        </div>
    </div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Đã chốt / Đang giữ / Tổng lượt</div>
        <div class="h5 mb-0">{{ $voucher->redeemed_count }} / {{ $voucher->held_count }} / {{ $voucher->usage_limit ?? '∞' }}</div>
        <div class="small text-muted">Tỷ lệ dùng: {{ $voucher->usage_rate_label }}</div>
    </div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Tổng tiền đã giảm</div>
        <div class="h5 mb-0">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $voucher->total_discount_amount) }}</div>
        <div class="small text-muted">Đơn tối thiểu: {{ \App\Domains\Shared\MoneyService::formatVnd((int) $voucher->min_order) }}</div>
    </div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Trạng thái &amp; Chính sách hủy</div>
        <div><span class="badge {{ $voucher->status_badge }}">{{ $voucher->status_label }}</span></div>
        <div class="small text-muted mt-1">{{ $voucher->restore_on_cancel ? 'Khôi phục lượt khi hủy/hoàn đơn' : 'Không khôi phục khi hủy/hoàn đơn' }}</div>
    </div></div></div>
</div>

@if($canManage)
<div class="row g-3 mb-4">
    <div class="col-lg-8">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Cập nhật thông tin / Gia hạn voucher</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('e04.update', $voucher->id) }}" class="row g-2">
                    @csrf
                    @method('PUT')
                    <div class="col-md-6">
                        <label class="form-label small" for="u-name">Tên chương trình</label>
                        <input class="form-control form-control-sm" id="u-name" name="name" maxlength="120" required value="{{ $voucher->name }}">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small" for="u-type">Loại</label>
                        <select class="form-select form-select-sm" id="u-type" name="type">
                            <option value="percent" @selected($voucher->type === 'percent')>%</option>
                            <option value="fixed" @selected($voucher->type === 'fixed')>VND</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small" for="u-value">Giá trị</label>
                        <input class="form-control form-control-sm" id="u-value" type="number" name="value" min="1" required value="{{ $voucher->value }}">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small" for="u-max">Trần giảm</label>
                        <input class="form-control form-control-sm" id="u-max" type="number" name="max_discount" min="1" value="{{ $voucher->max_discount }}">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small" for="u-min">Đơn tối thiểu</label>
                        <input class="form-control form-control-sm" id="u-min" type="number" name="min_order" min="0" value="{{ $voucher->min_order }}">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small" for="u-usage">Tổng lượt</label>
                        <input class="form-control form-control-sm" id="u-usage" type="number" name="usage_limit" min="1" value="{{ $voucher->usage_limit }}">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small" for="u-per">Lượt / khách</label>
                        <input class="form-control form-control-sm" id="u-per" type="number" name="per_customer_limit" min="1" value="{{ $voucher->per_customer_limit }}">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small" for="u-expires">Hết hạn mới</label>
                        <input class="form-control form-control-sm" id="u-expires" name="expires_at" value="{{ $voucher->expires_at }}" placeholder="YYYY-MM-DD HH:MM:SS">
                    </div>
                    <div class="col-md-6 d-flex align-items-end">
                        <div class="form-check">
                            <input type="hidden" name="restore_on_cancel" value="0">
                            <input class="form-check-input" type="checkbox" id="u-restore" name="restore_on_cancel" value="1" @checked($voucher->restore_on_cancel)>
                            <label class="form-check-label small" for="u-restore">Khôi phục khi hủy/hoàn</label>
                        </div>
                    </div>
                    <div class="col-12 mt-2">
                        <button class="btn btn-sm btn-primary" type="submit">Lưu thay đổi</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Thu hồi voucher</h2></div>
            <div class="card-body">
                @if($voucher->active)
                    <form method="post" action="{{ route('e04.revoke', $voucher->id) }}" class="row g-2">
                        @csrf
                        <div class="col-12">
                            <label class="form-label small" for="r-reason">Lý do thu hồi <span class="text-danger">*</span></label>
                            <input class="form-control form-control-sm" id="r-reason" name="reason" minlength="3" maxlength="255" required placeholder="VD: Kết thúc sớm chương trình">
                        </div>
                        <div class="col-12">
                            <button class="btn btn-sm btn-danger" type="submit">Thu hồi lượt chưa dùng</button>
                        </div>
                        <div class="col-12 small text-muted">Đơn hàng và lịch sử sử dụng cũ được giữ nguyên hoàn toàn.</div>
                    </form>
                @else
                    <div class="text-muted small">Voucher này đã được thu hồi. Các lượt chưa dùng không còn hiệu lực.</div>
                @endif
            </div>
        </div>
    </div>
</div>
@endif

<div class="card mb-4">
    <div class="card-header"><h2 class="h6 mb-0">Đơn hàng đang giữ chỗ chờ thanh toán</h2></div>
    @if($active_holds->isEmpty())
        <div class="card-body text-center text-muted py-4"><strong>Chưa có dữ liệu</strong></div>
    @else
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th class="ps-3">Đơn hàng</th><th>Khách hàng</th><th class="text-end">Tiền giảm giữ chỗ</th><th class="pe-3">Thời điểm tạo đơn</th></tr></thead>
                <tbody>
                @foreach($active_holds as $hold)
                    <tr>
                        <td class="ps-3">#{{ $hold->order_id }} {{ $hold->order_code ? '('.$hold->order_code.')' : '' }}</td>
                        <td>{{ $hold->customer_name ?? 'Khách lẻ' }}</td>
                        <td class="text-end">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $hold->voucher_discount) }}</td>
                        <td class="pe-3 small">{{ \App\Support\VnDate::show($hold->created_at) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

<div class="card">
    <div class="card-header"><h2 class="h6 mb-0">Lịch sử sử dụng voucher</h2></div>
    @if($redemptions->isEmpty())
        <div class="card-body text-center text-muted py-4"><strong>Chưa có dữ liệu</strong></div>
    @else
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th class="ps-3">Thời điểm</th><th>Đơn hàng</th><th>Khách hàng</th><th class="text-end">Giá trị giảm</th><th class="pe-3">Trạng thái</th></tr></thead>
                <tbody>
                @foreach($redemptions as $item)
                    <tr>
                        <td class="ps-3 small">{{ \App\Support\VnDate::show($item->created_at) }}</td>
                        <td>#{{ $item->order_id }} {{ $item->order_code ? '('.$item->order_code.')' : '' }}</td>
                        <td>{{ $item->customer_name ?? 'Khách lẻ' }}</td>
                        <td class="text-end">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $item->discount_amount) }}</td>
                        <td class="pe-3 small">{{ $item->redemption_status_label }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
