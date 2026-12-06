@extends('layouts.metis')
@section('title', 'CRM & Marketing · '.$shop['shop_name'])
@section('topbar', 'CRM & Marketing')
@section('content')
@php $money = fn ($value) => number_format((int) $value, 0, ',', '.').' ₫'; @endphp
<x-page-header title="CRM & Marketing" subtitle="Khách hàng 360°, phân nhóm, điểm thưởng, chiến dịch, voucher và đồng ý nhận tin." />

<ul class="nav nav-pills gap-2 mb-3 flex-wrap">
    <li class="nav-item"><button class="nav-link active" data-bs-toggle="pill" data-bs-target="#customers" type="button">Khách hàng</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#segments" type="button">Phân nhóm</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#campaigns" type="button">Chiến dịch</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#vouchers" type="button">Voucher</button></li>
</ul>

<div class="tab-content">
    <div class="tab-pane fade show active" id="customers">
        <form method="get" class="filter-bar mb-3"><div class="filter-field flex-grow-1"><label for="crm-q">Tìm khách hàng</label><input class="form-control" id="crm-q" name="q" value="{{ $query }}" placeholder="Tên, email hoặc số điện thoại"></div><button class="btn btn-outline-secondary align-self-end">Tìm</button></form>
        <div class="card"><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th class="ps-3">Khách hàng</th><th>Liên hệ</th><th>Nhận tin</th><th>Điểm</th><th>Hạng</th><th></th></tr></thead><tbody>
        @foreach($customers as $customer)
            <tr><td class="ps-3"><strong>{{ $customer->name }}</strong></td><td><div>{{ $customer->email }}</div><small class="text-muted">{{ $customer->phone ?: 'Chưa có SĐT' }}</small></td><td><span class="badge {{ $customer->marketing_email ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' }}">Email {{ $customer->marketing_email ? 'bật' : 'tắt' }}</span> <span class="badge {{ $customer->marketing_sms ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' }}">SMS {{ $customer->marketing_sms ? 'bật' : 'tắt' }}</span></td><td>{{ (int) ($customer->points ?? 0) }}</td><td>{{ match($customer->tier ?? 'standard') { 'gold' => 'Vàng', 'silver' => 'Bạc', default => 'Thường' } }}</td><td><a class="btn btn-sm btn-outline-primary" href="{{ route('admin.crm.customer', $customer->id) }}">Xem 360°</a></td></tr>
        @endforeach
        </tbody></table></div></div>
    </div>

    <div class="tab-pane fade" id="segments">
        <div class="row g-3"><div class="col-lg-5"><div class="card"><div class="card-header"><h2 class="h6 mb-0">Tạo phân nhóm</h2></div><div class="card-body"><form method="post" action="{{ route('admin.crm.segment') }}">@csrf
            <div class="mb-2"><input class="form-control" name="name" maxlength="120" placeholder="Tên nhóm" required></div>
            <div class="mb-2"><select class="form-select" name="kind"><option value="manual">Chọn thủ công</option><option value="consent">Đã đồng ý nhận email</option></select></div>
            <div class="table-responsive mb-3" style="max-height:280px"><table class="table table-sm align-middle mb-0"><tbody>@foreach($customers as $customer)<tr><td><label class="d-flex gap-2 mb-0"><input type="checkbox" name="customer_ids[]" value="{{ $customer->id }}"><span>{{ $customer->name }}</span></label></td></tr>@endforeach</tbody></table></div>
            <button class="btn btn-primary w-100">Tạo nhóm</button>
        </form></div></div></div><div class="col-lg-7"><div class="card"><div class="card-header"><h2 class="h6 mb-0">Danh sách phân nhóm</h2></div><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th class="ps-3">Tên</th><th>Loại</th><th></th></tr></thead><tbody>@foreach($segments as $segment)<tr><td class="ps-3">{{ $segment->name }}</td><td>{{ $segment->kind === 'consent' ? 'Đồng ý nhận email' : 'Thủ công' }}</td><td></td></tr>@endforeach</tbody></table></div></div></div></div>
    </div>

    <div class="tab-pane fade" id="campaigns">
        <div class="row g-3"><div class="col-lg-5"><div class="card"><div class="card-header"><h2 class="h6 mb-0">Tạo chiến dịch</h2></div><div class="card-body"><form method="post" action="{{ route('admin.crm.campaign') }}">@csrf
            <div class="mb-2"><input class="form-control" name="name" maxlength="120" placeholder="Tên chiến dịch" required></div>
            <div class="mb-2"><select class="form-select" name="channel"><option value="email">Email</option><option value="sms">SMS</option><option value="note">Ghi chú nội bộ</option></select></div>
            <div class="mb-2"><select class="form-select" name="segment_id"><option value="">Tự động theo quyền đồng ý</option>@foreach($segments as $segment)<option value="{{ $segment->id }}">{{ $segment->name }}</option>@endforeach</select></div>
            <div class="mb-2"><input class="form-control" name="subject" maxlength="160" placeholder="Tiêu đề"></div>
            <div class="mb-3"><textarea class="form-control" name="content" rows="5" maxlength="5000" placeholder="Nội dung chiến dịch" required></textarea></div>
            <div class="d-flex gap-2"><button class="btn btn-outline-secondary" name="action" value="draft">Lưu nháp</button><button class="btn btn-primary" name="action" value="send">Tạo danh sách gửi</button></div>
        </form></div></div></div><div class="col-lg-7"><div class="card"><div class="card-header"><h2 class="h6 mb-0">Chiến dịch gần đây</h2></div><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th class="ps-3">Tên</th><th>Kênh</th><th>Trạng thái</th></tr></thead><tbody>@foreach($campaigns as $campaign)<tr><td class="ps-3">{{ $campaign->name }}</td><td>{{ strtoupper($campaign->channel) }}</td><td>{{ $campaign->status }}</td></tr>@endforeach</tbody></table></div></div></div></div>
    </div>

    <div class="tab-pane fade" id="vouchers">
        <div class="row g-3"><div class="col-lg-5"><div class="card"><div class="card-header"><h2 class="h6 mb-0">Tạo voucher</h2></div><div class="card-body"><form method="post" action="{{ route('admin.crm.voucher') }}">@csrf
            <div class="row g-2"><div class="col-md-6"><input class="form-control" name="code" maxlength="40" pattern="[A-Za-z0-9_-]+" placeholder="Mã, ví dụ GIAM10" required></div><div class="col-md-6"><input class="form-control" name="name" maxlength="120" placeholder="Tên chương trình" required></div><div class="col-md-6"><select class="form-select" name="type"><option value="fixed">Giảm tiền</option><option value="percent">Giảm phần trăm</option></select></div><div class="col-md-6"><input class="form-control" name="value" type="number" min="1" placeholder="Giá trị / %" required></div><div class="col-md-6"><input class="form-control" name="min_order" type="number" min="0" value="0" placeholder="Đơn tối thiểu"></div><div class="col-md-6"><input class="form-control" name="usage_limit" type="number" min="1" placeholder="Tổng lượt (để trống = không giới hạn)"></div><div class="col-md-6"><input class="form-control" name="per_customer_limit" type="number" min="1" value="1" required></div><div class="col-md-6"><input class="form-control" name="starts_at" type="datetime-local"></div><div class="col-12"><input class="form-control" name="expires_at" type="datetime-local"></div><div class="col-12"><button class="btn btn-primary w-100">Tạo voucher</button></div></div>
        </form></div></div></div><div class="col-lg-7"><div class="card"><div class="card-header"><h2 class="h6 mb-0">Mã ưu đãi</h2></div><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th class="ps-3">Mã</th><th>Loại</th><th>Giá trị</th><th>Trạng thái</th><th></th></tr></thead><tbody>@foreach($vouchers as $voucher)<tr><td class="ps-3"><strong>{{ $voucher->code }}</strong><div class="small text-muted">{{ $voucher->name }}</div></td><td>{{ $voucher->type === 'percent' ? 'Phần trăm' : 'Tiền' }}</td><td>{{ $voucher->type === 'percent' ? $voucher->value.'%' : $money($voucher->value) }}</td><td>{{ $voucher->active ? 'Đang dùng' : 'Tạm dừng' }}</td><td><form method="post" action="{{ route('admin.crm.voucher.toggle', $voucher->id) }}">@csrf<button class="btn btn-sm btn-outline-secondary">{{ $voucher->active ? 'Tắt' : 'Bật' }}</button></form></td></tr>@endforeach</tbody></table></div></div></div></div>
    </div>
</div>
@endsection
