@extends('layouts.metis')
@section('title', 'Thẻ thành viên '.$card['member_code'].' · '.$shop['shop_name'])
@section('topbar', 'Thành viên & tích điểm')

@section('content')
<x-page-header
    :title="'Thẻ thành viên '.$card['member_code']"
    :subtitle="$card['name'].' · Hạng '.$card['tier_name'].' · '.$card['status_label']"
    :back="\App\Domains\Shared\RbacService::allowed('crm.view') ? ['url' => route('e02.index'), 'label' => 'Về danh sách thành viên'] : (\App\Domains\Shared\RbacService::hasAnyRole(['owner', 'manager', 'cashier']) ? ['url' => route('e02.paid-cards'), 'label' => 'Về thẻ thành viên trả phí'] : null)"
>
    @if($card['status'] === 'active')
        <a class="btn btn-outline-primary" href="{{ route('e02.members.qr', $card['customer_id']) }}">Tạo mã QR thành viên</a>
    @endif
</x-page-header>

<div class="row g-3 mb-4">
    <div class="col-md-3"><div class="card h-100"><div class="card-body"><div class="text-muted small">Điểm hiện có</div><div class="h5 mb-0">{{ number_format($card['points'], 0, ',', '.') }}</div></div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body"><div class="text-muted small">Điểm tích lũy</div><div class="h5 mb-0">{{ number_format($card['lifetime_points'], 0, ',', '.') }}</div></div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body"><div class="text-muted small">Hạng</div><div class="h5 mb-0">{{ $card['tier_name'] }}</div></div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Tổng sổ cái</div>
        <div class="h5 mb-0">{{ number_format($ledgerSum, 0, ',', '.') }}</div>
        @if($ledgerSum !== $card['points'])<span class="badge bg-warning-subtle text-warning-emphasis">Lệch số dư, cần đối soát</span>@endif
    </div></div></div>
</div>

@if($card['status'] === 'active' && ($canAdjust || $canRedeem))
<div class="row g-3 mb-4">
    @if($canAdjust)
        <div class="col-md-6"><div class="card h-100"><div class="card-header"><h2 class="h6 mb-0">Điều chỉnh điểm (có lý do, ghi người duyệt)</h2></div><div class="card-body">
            <form method="post" action="{{ route('e02.members.adjust', $card['customer_id']) }}" class="row g-2">@csrf
                <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <div class="col-md-4"><label class="form-label small" for="adj-dir">Loại</label><select class="form-select form-select-sm" id="adj-dir" name="direction"><option value="add">Cộng điểm</option><option value="subtract">Trừ điểm</option></select></div>
                <div class="col-md-4"><label class="form-label small" for="adj-points">Số điểm</label><input class="form-control form-control-sm" id="adj-points" type="number" name="points" min="1" step="1" required></div>
                <div class="col-12"><label class="form-label small" for="adj-reason">Lý do</label><input class="form-control form-control-sm" id="adj-reason" name="reason" minlength="5" maxlength="200" required></div>
                <div class="col-12"><button class="btn btn-sm btn-primary" type="submit">Ghi điều chỉnh</button></div>
            </form>
        </div></div></div>
    @endif
    @if($canRedeem)
        <div class="col-md-6"><div class="card h-100"><div class="card-header"><h2 class="h6 mb-0">Đổi điểm lấy voucher</h2></div><div class="card-body">
            <form method="post" action="{{ route('e02.members.redeem-voucher', $card['customer_id']) }}" class="row g-2">@csrf
                <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <div class="col-md-6"><label class="form-label small" for="rd-points">Số điểm đổi</label><input class="form-control form-control-sm" id="rd-points" type="number" name="points" min="{{ $rules['min_redeem_points'] }}" max="{{ $card['points'] }}" step="1" required></div>
                <div class="col-12 small text-muted">1 điểm = {{ number_format($rules['point_value_vnd'], 0, ',', '.') }}đ. Voucher dùng 1 lần, hiệu lực {{ $rules['voucher_valid_days'] }} ngày.</div>
                <div class="col-12"><button class="btn btn-sm btn-outline-primary" type="submit">Đổi điểm</button></div>
            </form>
        </div></div></div>
    @endif
</div>
@endif

<div class="card">
    <div class="card-header"><h2 class="h6 mb-0">Lịch sử giao dịch điểm</h2></div>
    @if($history->isEmpty())
        <div class="card-body text-center text-muted py-5"><strong>Chưa có dữ liệu</strong></div>
    @else
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th class="ps-3">Thời điểm</th><th>Loại</th><th>Nguồn</th><th class="text-end">Số điểm</th><th class="text-end">Số dư sau</th><th>Người thực hiện</th><th class="pe-3">Ghi chú</th></tr></thead>
                <tbody>
                @foreach($history as $row)
                    <tr>
                        <td class="ps-3 small">{{ \App\Support\VnDate::show($row->created_at) }}</td>
                        <td>{{ $row->kind_label }}</td>
                        <td class="small">{{ $row->source_label }}</td>
                        <td class="text-end {{ $row->points < 0 ? 'text-danger' : 'text-success' }}">{{ $row->points > 0 ? '+' : '' }}{{ number_format($row->points, 0, ',', '.') }}</td>
                        <td class="text-end">{{ number_format($row->balance_after, 0, ',', '.') }}</td>
                        <td>{{ $row->actor_name ?? 'Hệ thống' }}</td>
                        <td class="pe-3 small">{{ $row->note }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
