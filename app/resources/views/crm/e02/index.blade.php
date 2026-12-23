@extends('layouts.metis')
@section('title', 'Thành viên & tích điểm · '.$shop['shop_name'])
@section('topbar', 'Thành viên & tích điểm')

@section('content')
<x-page-header
    title="Thành viên & tích điểm"
    subtitle="Điểm là sổ cái bất biến: mọi biến động là một giao dịch mới, số dư luôn bằng tổng sổ cái và không bao giờ âm."
/>

@include('crm.e02._nav')

<div class="row g-3 mb-4">
    <div class="col-md-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Điểm phát hành ({{ \App\Support\VnDate::show($stats['from']) }} → {{ \App\Support\VnDate::show($stats['to']) }})</div>
        <div class="h5 mb-0">{{ number_format($stats['issued'], 0, ',', '.') }}</div>
    </div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Điểm đã dùng</div>
        <div class="h5 mb-0">{{ number_format($stats['redeemed'], 0, ',', '.') }}</div>
    </div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Hết hạn / thu hồi</div>
        <div class="h5 mb-0">{{ number_format($stats['expired'], 0, ',', '.') }} / {{ number_format($stats['reversed'], 0, ',', '.') }}</div>
    </div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Khách quay lại (≥ 2 đơn trong kỳ)</div>
        @if($stats['returning_rate_percent'] === null)
            <div class="h6 mb-0 text-muted">Chưa có dữ liệu</div>
        @else
            <div class="h5 mb-0">{{ $stats['returning_members'] }} / {{ $stats['buying_members'] }} ({{ $stats['returning_rate_percent'] }}%)</div>
        @endif
    </div></div></div>
</div>

<form method="get" action="{{ route('e02.index') }}" class="d-flex gap-2 align-items-end mb-4 flex-wrap">
    <div><label class="form-label small" for="stats-from">Từ ngày</label><input class="form-control form-control-sm" id="stats-from" type="date" name="from" value="{{ $stats['from'] }}"></div>
    <div><label class="form-label small" for="stats-to">Đến ngày</label><input class="form-control form-control-sm" id="stats-to" type="date" name="to" value="{{ $stats['to'] }}"></div>
    <button class="btn btn-sm btn-outline-primary" type="submit">Xem thống kê</button>
    <span class="small text-muted">Thành viên: {{ $stats['members'] }} · Điểm đang lưu hành: {{ number_format($stats['outstanding_points'], 0, ',', '.') }}</span>
</form>

<div class="card mb-4">
    <div class="card-header"><h2 class="h6 mb-0">Quy tắc tích &amp; đổi điểm đang áp dụng</h2></div>
    <div class="card-body small">
        <ul class="mb-0">
            <li>Tích điểm: 1 điểm cho mỗi {{ number_format($rules['earn_vnd_per_point'], 0, ',', '.') }}đ · {{ $rules['earn_base'] }} · {{ $rules['earn_rounding'] }}.</li>
            <li>Món loại trừ: {{ $rules['excluded_items'] }}.</li>
            <li>Đổi điểm: 1 điểm = {{ number_format($rules['point_value_vnd'], 0, ',', '.') }}đ, tối thiểu {{ $rules['min_redeem_points'] }} điểm/lần, tối đa {{ $rules['max_order_percent'] }}% giá trị đơn; voucher đổi điểm hiệu lực {{ $rules['voucher_valid_days'] }} ngày.</li>
            <li>Thu hồi thiếu điểm: {{ $rules['shortfall_policy'] }}.</li>
            <li>Mã QR thành viên hết hạn sau {{ $rules['qr_ttl_minutes'] }} phút.</li>
        </ul>
    </div>
</div>

@if($mismatches->isNotEmpty())
    <div class="alert alert-warning">
        <strong>Cần đối soát:</strong> {{ $mismatches->count() }} khách có số dư khác tổng sổ cái (dữ liệu cũ).
        @foreach($mismatches->take(10) as $row)
            <span class="badge bg-warning-subtle text-warning-emphasis">{{ $row->name }}: {{ $row->points }} / sổ cái {{ $row->ledger_points }}</span>
        @endforeach
    </div>
@endif

<div class="card mb-4" id="hang-thanh-vien">
    <div class="card-header"><h2 class="h6 mb-0">Hạng thành viên, điều kiện &amp; quyền lợi</h2></div>
    @if($tiers->isEmpty())
        <div class="card-body text-center text-muted py-4"><strong>Chưa có dữ liệu</strong><div class="small">Chưa khai báo hạng thành viên.</div></div>
    @else
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th class="ps-3">Thứ tự</th><th>Mã</th><th>Tên hạng</th><th class="text-end">Ngưỡng điểm</th><th class="text-end">Ngưỡng chi tiêu</th><th class="text-end">Ưu đãi</th><th>Quyền lợi</th><th class="text-end">Thành viên</th><th class="pe-3">Trạng thái</th></tr></thead>
                <tbody>
                @foreach($tiers as $tier)
                    <tr>
                        <td class="ps-3">{{ $tier->sort_order }}</td>
                        <td><code>{{ $tier->code }}</code></td>
                        <td>{{ $tier->name }}</td>
                        <td class="text-end">{{ number_format($tier->min_points, 0, ',', '.') }}</td>
                        <td class="text-end">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $tier->min_spend) }}</td>
                        <td class="text-end">{{ $tier->discount_percent }}%</td>
                        <td class="small">
                            @forelse($tier->benefits_list as $benefit)
                                <div>{{ $benefit['title'] }}@if($benefit['condition']) · {{ $benefit['condition'] }}@endif @if($benefit['limit']) · tối đa {{ $benefit['limit'] }} lượt/tháng @endif</div>
                            @empty
                                <span class="text-muted">—</span>
                            @endforelse
                        </td>
                        <td class="text-end">{{ $tier->members }}</td>
                        <td class="pe-3">
                            <span class="badge {{ $tier->active ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' }}">{{ $tier->active ? 'Đang áp dụng' : 'Tạm dừng' }}</span>
                            @if($canManage)
                                <form method="post" action="{{ route('e02.tiers.toggle', $tier->id) }}" class="d-inline">@csrf
                                    <button class="btn btn-sm btn-link p-0 ms-1" type="submit">{{ $tier->active ? 'Tạm dừng' : 'Bật lại' }}</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
    @if($canManage)
        <div class="card-body border-top">
            <form method="post" action="{{ route('e02.tiers.store') }}" class="row g-2">
                @csrf
                <div class="col-md-2"><label class="form-label small" for="tier-code">Mã hạng</label><input class="form-control form-control-sm" id="tier-code" name="code" maxlength="20" required></div>
                <div class="col-md-2"><label class="form-label small" for="tier-name">Tên hạng</label><input class="form-control form-control-sm" id="tier-name" name="name" maxlength="80" required></div>
                <div class="col-md-1"><label class="form-label small" for="tier-order">Thứ tự</label><input class="form-control form-control-sm" id="tier-order" type="number" name="sort_order" min="0" max="1000" required></div>
                <div class="col-md-2"><label class="form-label small" for="tier-points">Ngưỡng điểm trong kỳ</label><input class="form-control form-control-sm" id="tier-points" type="number" name="min_points" min="0" value="0"></div>
                <div class="col-md-2"><label class="form-label small" for="tier-spend">Ngưỡng chi tiêu (VND)</label><input class="form-control form-control-sm" id="tier-spend" type="number" name="min_spend" min="0" step="1" value="0"></div>
                <div class="col-md-1"><label class="form-label small" for="tier-discount">Ưu đãi %</label><input class="form-control form-control-sm" id="tier-discount" type="number" name="discount_percent" min="0" max="100" value="0"></div>
                <div class="col-md-4"><label class="form-label small" for="tier-benefit">Quyền lợi</label><input class="form-control form-control-sm" id="tier-benefit" name="benefits[0][title]" maxlength="120" placeholder="Ví dụ: Tặng 1 ly size L"></div>
                <div class="col-md-4"><label class="form-label small" for="tier-benefit-cond">Điều kiện</label><input class="form-control form-control-sm" id="tier-benefit-cond" name="benefits[0][condition]" maxlength="255" placeholder="Ví dụ: Đơn từ 100.000đ"></div>
                <div class="col-md-2"><label class="form-label small" for="tier-benefit-limit">Giới hạn lượt/tháng</label><input class="form-control form-control-sm" id="tier-benefit-limit" type="number" name="benefits[0][limit]" min="1" max="1000"></div>
                <div class="col-md-2 d-flex align-items-end"><button class="btn btn-sm btn-primary" type="submit">Thêm hạng</button></div>
            </form>
        </div>
    @endif
</div>

@if($canManage)
<div class="row g-3 mb-4">
    <div class="col-md-6"><div class="card h-100"><div class="card-header"><h2 class="h6 mb-0">Xét lên / duy trì hạng</h2></div><div class="card-body">
        <form method="post" action="{{ route('e02.tiers.review') }}" class="row g-2">@csrf
            <div class="col-md-5"><label class="form-label small" for="review-months">Kỳ xét (tháng gần nhất)</label><input class="form-control form-control-sm" id="review-months" type="number" name="period_months" min="1" max="36" value="12" required></div>
            <div class="col-md-7 d-flex align-items-end"><div class="form-check"><input class="form-check-input" type="checkbox" id="review-downgrade" name="allow_downgrade" value="1"><label class="form-check-label small" for="review-downgrade">Hạ hạng khách không còn đạt điều kiện</label></div></div>
            <div class="col-12"><button class="btn btn-sm btn-outline-primary" type="submit">Xét hạng</button></div>
        </form>
    </div></div></div>
    <div class="col-md-6"><div class="card h-100"><div class="card-header"><h2 class="h6 mb-0">Xử lý điểm hết hạn &amp; đơn hủy</h2></div><div class="card-body">
        <form method="post" action="{{ route('e02.expire') }}" class="row g-2 mb-2">@csrf
            <div class="col-md-5"><label class="form-label small" for="expire-months">Hiệu lực mỗi lô (tháng)</label><input class="form-control form-control-sm" id="expire-months" type="number" name="valid_months" min="1" max="60" value="12" required></div>
            <div class="col-md-7 d-flex align-items-end"><button class="btn btn-sm btn-outline-danger" type="submit">Ghi hết hạn điểm quá hạn</button></div>
        </form>
        <form method="post" action="{{ route('e02.reconcile-cancellations') }}">@csrf
            <button class="btn btn-sm btn-outline-secondary" type="submit">Thu hồi điểm của đơn đã hủy</button>
        </form>
    </div></div></div>
    <div class="col-md-6"><div class="card h-100"><div class="card-header"><h2 class="h6 mb-0">Tặng điểm sinh nhật</h2></div><div class="card-body">
        <form method="post" action="{{ route('e02.bonus.birthday') }}" class="row g-2">@csrf
            <div class="col-md-3"><label class="form-label small" for="bd-points">Số điểm</label><input class="form-control form-control-sm" id="bd-points" type="number" name="points" min="1" max="100000" required></div>
            <div class="col-md-4"><label class="form-label small" for="bd-mode">Chạy theo</label><select class="form-select form-select-sm" id="bd-mode" name="mode"><option value="day">Ngày sinh nhật</option><option value="month">Tháng sinh nhật</option></select></div>
            <div class="col-md-5"><label class="form-label small" for="bd-date">Ngày chạy</label><input class="form-control form-control-sm" id="bd-date" type="date" name="date" value="{{ now()->toDateString() }}" required></div>
            <div class="col-12"><button class="btn btn-sm btn-outline-primary" type="submit">Tặng điểm (mỗi khách 1 lần/năm)</button></div>
        </form>
    </div></div></div>
    <div class="col-md-6"><div class="card h-100"><div class="card-header"><h2 class="h6 mb-0">Tặng điểm theo sự kiện</h2></div><div class="card-body">
        <form method="post" action="{{ route('e02.bonus.event') }}" class="row g-2">@csrf
            <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
            <div class="col-md-4"><label class="form-label small" for="ev-code">Mã sự kiện</label><input class="form-control form-control-sm" id="ev-code" name="event_code" maxlength="30" required></div>
            <div class="col-md-8"><label class="form-label small" for="ev-name">Tên sự kiện</label><input class="form-control form-control-sm" id="ev-name" name="event_name" maxlength="120" required></div>
            <div class="col-md-4"><label class="form-label small" for="ev-points">Số điểm</label><input class="form-control form-control-sm" id="ev-points" type="number" name="points" min="1" max="100000" required></div>
            <div class="col-md-4"><label class="form-label small" for="ev-max">Tối đa người nhận</label><input class="form-control form-control-sm" id="ev-max" type="number" name="max_recipients" min="1" max="10000" required></div>
            <div class="col-12 small text-muted">Chọn khách nhận thưởng ở danh sách thành viên bên dưới (ô chọn), rồi bấm nút.</div>
            <div class="col-12"><button class="btn btn-sm btn-outline-primary" type="submit">Tặng điểm sự kiện</button></div>
        </form>
    </div></div></div>
</div>
@endif

<div class="card" id="danh-sach-thanh-vien">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <h2 class="h6 mb-0">Danh sách thành viên</h2>
        <form method="get" action="{{ route('e02.index') }}" class="d-flex gap-2">
            <input class="form-control form-control-sm" name="q" value="{{ $search }}" maxlength="120" placeholder="Tên, SĐT hoặc mã khách">
            <button class="btn btn-sm btn-outline-primary" type="submit">Tìm</button>
        </form>
    </div>
    @if($members->isEmpty())
        <div class="card-body text-center text-muted py-5"><strong>Chưa có dữ liệu</strong></div>
    @else
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr>@if($canManage)<th class="ps-3"></th>@endif<th class="ps-3">Mã thành viên</th><th>Khách hàng</th><th>Hạng</th><th class="text-end">Điểm hiện có</th><th class="text-end">Điểm tích lũy</th><th class="pe-3"></th></tr></thead>
                <tbody>
                @foreach($members as $member)
                    <tr>
                        @if($canManage)<td class="ps-3"><input class="form-check-input e02-event-pick" type="checkbox" value="{{ $member->id }}" aria-label="Chọn {{ $member->name }}"></td>@endif
                        <td class="ps-3"><code>{{ $member->code ?: 'TV'.str_pad((string) $member->id, 6, '0', STR_PAD_LEFT) }}</code></td>
                        <td>{{ $member->name }}</td>
                        <td>{{ $member->tier ?? 'Chưa xếp hạng' }}</td>
                        <td class="text-end">{{ number_format((int) $member->points, 0, ',', '.') }}</td>
                        <td class="text-end">{{ number_format((int) $member->lifetime_points, 0, ',', '.') }}</td>
                        <td class="pe-3 text-end"><a class="btn btn-sm btn-outline-secondary" href="{{ route('e02.members.show', $member->id) }}">Thẻ &amp; lịch sử</a></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

@if($canManage)
<script>
document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form.action || form.action.indexOf('/bonus/event') === -1) { return; }
    form.querySelectorAll('input[name="customer_ids[]"]').forEach(function (el) { el.remove(); });
    document.querySelectorAll('.e02-event-pick:checked').forEach(function (box) {
        var input = document.createElement('input');
        input.type = 'hidden'; input.name = 'customer_ids[]'; input.value = box.value;
        form.appendChild(input);
    });
});
</script>
@endif
@endsection
