@extends('layouts.metis')
@section('title', 'Khách hàng · '.$shop['shop_name'])
@section('topbar', 'Quản lý khách hàng')

@section('content')
<x-page-header
    title="Quản lý khách hàng"
    subtitle="Hồ sơ tối thiểu, mã khách duy nhất, phân loại theo giao dịch hợp lệ, nhãn, nhóm và hợp nhất hồ sơ trùng. Liên hệ được che theo quyền; quảng cáo chỉ gửi khi khách đồng ý riêng."
/>

@include('crm.e01._nav')

@if($canEdit)
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Thêm khách hàng</h2>
        @if($missingCodes > 0)
            <form method="post" action="{{ route('e01.customers.assign-codes') }}">
                @csrf
                <button class="btn btn-sm btn-outline-secondary" type="submit">Cấp mã cho {{ $missingCodes }} hồ sơ cũ chưa có mã</button>
            </form>
        @endif
    </div>
    <div class="card-body">
        <form method="post" action="{{ route('e01.customers.store') }}" class="row g-3">
            @csrf
            <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
            <div class="col-md-3">
                <label class="form-label" for="c-name">Họ tên <span class="text-danger">*</span></label>
                <input class="form-control" id="c-name" name="name" maxlength="80" required value="{{ old('name') }}">
            </div>
            <div class="col-md-2">
                <label class="form-label" for="c-phone">Số điện thoại</label>
                <input class="form-control" id="c-phone" name="phone" maxlength="25" value="{{ old('phone') }}" placeholder="09xxxxxxxx">
            </div>
            <div class="col-md-3">
                <label class="form-label" for="c-email">Email <span class="text-danger">*</span></label>
                <input class="form-control" id="c-email" type="email" name="email" maxlength="160" required value="{{ old('email') }}">
            </div>
            <div class="col-md-2">
                <label class="form-label" for="c-birthday">Ngày sinh (tùy chọn)</label>
                <input class="form-control" id="c-birthday" type="date" name="birthday" value="{{ old('birthday') }}">
            </div>
            <div class="col-md-2 d-flex flex-column justify-content-end">
                <div class="form-check small">
                    <input class="form-check-input" type="checkbox" id="c-purpose" name="birthday_purpose" value="1">
                    <label class="form-check-label" for="c-purpose">Khách đồng ý cho ngày sinh để nhận ưu đãi sinh nhật</label>
                </div>
                <div class="form-check small">
                    <input class="form-check-input" type="checkbox" id="c-dup" name="allow_duplicate" value="1">
                    <label class="form-check-label" for="c-dup">Vẫn tạo nếu trùng SĐT (sẽ hợp nhất sau)</label>
                </div>
            </div>
            <div class="col-12 d-flex align-items-center gap-3">
                <button class="btn btn-primary" type="submit">Tạo hồ sơ</button>
                <span class="small text-muted">Khách mới mặc định KHÔNG nhận quảng cáo; ghi nhận đồng ý riêng trong hồ sơ.</span>
            </div>
        </form>
    </div>
</div>
@endif

<div class="card">
    <div class="card-header">
        <form method="get" action="{{ route('e01.index') }}" class="row g-2 align-items-end">
            <div class="col-md-3"><input class="form-control form-control-sm" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Tên, mã, SĐT, email"></div>
            <div class="col-md-2">
                <select class="form-select form-select-sm" name="class" aria-label="Phân loại">
                    <option value="">Mọi phân loại</option>
                    @foreach($classes as $key => $label)<option value="{{ $key }}" @selected(($filters['class'] ?? '') === $key)>{{ $label }}</option>@endforeach
                </select>
            </div>
            <div class="col-md-2">
                <select class="form-select form-select-sm" name="tier" aria-label="Hạng">
                    <option value="">Mọi hạng</option>
                    <option value="none" @selected(($filters['tier'] ?? '') === 'none')>Chưa có hạng</option>
                    @foreach($tiers as $tier)<option value="{{ $tier }}" @selected(($filters['tier'] ?? '') === $tier)>{{ $tier }}</option>@endforeach
                </select>
            </div>
            <div class="col-md-2">
                <select class="form-select form-select-sm" name="group_id" aria-label="Nhóm">
                    <option value="">Mọi nhóm</option>
                    @foreach($groups as $group)<option value="{{ $group->id }}" @selected((string) ($filters['group_id'] ?? '') === (string) $group->id)>{{ $group->name }}</option>@endforeach
                </select>
            </div>
            <div class="col-md-1"><input class="form-control form-control-sm" name="tag" value="{{ $filters['tag'] ?? '' }}" placeholder="Nhãn"></div>
            <div class="col-md-2 d-flex gap-2 align-items-center">
                <div class="form-check small mb-0">
                    <input class="form-check-input" type="checkbox" id="f-merged" name="include_merged" value="1" @checked(! empty($filters['include_merged']))>
                    <label class="form-check-label" for="f-merged">Cả hồ sơ đã hợp nhất</label>
                </div>
                <button class="btn btn-sm btn-outline-secondary" type="submit">Lọc</button>
            </div>
        </form>
    </div>
    @if(empty($rows))
        <div class="card-body text-center text-muted py-5"><strong>Chưa có dữ liệu</strong><div class="small mt-1">Không có khách hàng nào khớp điều kiện.</div></div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead><tr><th class="ps-3">Mã</th><th>Họ tên</th><th>Liên hệ</th><th>Hạng</th><th>Phân loại</th><th class="text-end">Số đơn</th><th class="text-end">Chi tiêu thuần</th><th>Mua gần nhất</th><th class="pe-3">Quảng cáo</th></tr></thead>
                <tbody>
                @foreach($rows as $row)
                    <tr>
                        <td class="ps-3"><a href="{{ route('e01.customers.show', $row['id']) }}">{{ $row['code'] !== '' ? $row['code'] : '#'.$row['id'] }}</a></td>
                        <td>
                            {{ $row['name'] }}
                            @if($row['merged_into_id'])<span class="badge bg-secondary-subtle text-secondary-emphasis">Đã hợp nhất</span>@endif
                            @foreach($row['tags'] as $tag)<span class="badge bg-light text-dark border">{{ $tag }}</span>@endforeach
                        </td>
                        <td class="small">{{ $row['phone'] }}<br>{{ $row['email'] }}</td>
                        <td>{{ $row['tier_label'] }}</td>
                        <td>@forelse($row['class_labels'] as $label)<span class="badge bg-info-subtle text-info-emphasis me-1">{{ $label }}</span>@empty<span class="text-muted small">—</span>@endforelse</td>
                        <td class="text-end">{{ $row['orders_count'] }}</td>
                        <td class="text-end">{{ \App\Domains\Shared\MoneyService::formatVnd($row['net_spend']) }}</td>
                        <td class="small">{{ \App\Support\VnDate::show($row['last_at'] ?? null) }}</td>
                        <td class="pe-3 small">{{ $row['marketing_email'] ? 'Email' : '' }} {{ $row['marketing_sms'] ? 'SMS' : '' }}@if(! $row['marketing_email'] && ! $row['marketing_sms'])<span class="text-muted">Không</span>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
    <div class="card-footer small text-muted">
        Ngưỡng phân loại: khách mới ≤ {{ \App\Domains\Crm\Services\E01_Crm\CustomerInsightService::NEW_DAYS }} ngày từ đơn đầu; thân thiết ≥ {{ \App\Domains\Crm\Services\E01_Crm\CustomerInsightService::LOYAL_MIN_ORDERS }} đơn hoặc ≥ {{ \App\Domains\Shared\MoneyService::formatVnd(\App\Domains\Crm\Services\E01_Crm\CustomerInsightService::LOYAL_MIN_SPEND) }}; lâu chưa quay lại > {{ \App\Domains\Crm\Services\E01_Crm\CustomerInsightService::LAPSED_DAYS }} ngày; VIP theo hạng cao nhất hoặc nhóm VIP được duyệt.
    </div>
</div>
@endsection
