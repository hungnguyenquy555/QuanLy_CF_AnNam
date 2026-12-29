@extends('layouts.metis')
@section('title', $customer['name'].' · '.$shop['shop_name'])
@section('topbar', 'Hồ sơ khách hàng')

@section('content')
<x-page-header
    :title="$customer['name'].($customer['code'] !== '' ? ' · '.$customer['code'] : '')"
    subtitle="Lịch sử mua, chỉ số chi tiêu thuần, món yêu thích, nhãn, nhóm, ghi chú và đồng ý nhận quảng cáo."
/>

@include('crm.e01._nav')

@if($mergedInto)
    <div class="alert alert-warning">Hồ sơ này đã được hợp nhất vào <a href="{{ route('e01.customers.show', $mergedInto->id) }}">{{ $mergedInto->code }} · {{ $mergedInto->name }}</a>. Mã {{ $customer['code'] }} vẫn tra cứu được và trỏ về hồ sơ chính.</div>
@endif
@if($mergedFrom->isNotEmpty())
    <div class="alert alert-info small mb-3">Đã hợp nhất từ: @foreach($mergedFrom as $m)<a href="{{ route('e01.customers.show', $m->id) }}">{{ $m->code }}</a>@if(! $loop->last), @endif @endforeach</div>
@endif

<div class="row g-3 mb-4">
    <div class="col-md-3"><div class="card h-100"><div class="card-body"><div class="text-muted small">Số đơn hợp lệ</div><div class="h5 mb-0">{{ $customer['orders_count'] }}</div></div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body"><div class="text-muted small">Chi tiêu thuần (đã trừ hoàn)</div><div class="h5 mb-0">{{ \App\Domains\Shared\MoneyService::formatVnd($customer['net_spend']) }}</div></div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body"><div class="text-muted small">Mua gần nhất</div><div class="h6 mb-0">{{ \App\Support\VnDate::show($customer['last_at'] ?? null, 'Chưa có') }}</div><div class="small text-muted">Đơn đầu: {{ \App\Support\VnDate::show($customer['first_at'] ?? null) }}</div></div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body"><div class="text-muted small">Hạng · Điểm</div><div class="h6 mb-0">{{ $customer['tier_label'] }} · {{ $customer['points'] ?? 0 }} điểm</div>
        <div class="mt-1">@foreach($customer['class_labels'] as $label)<span class="badge bg-info-subtle text-info-emphasis me-1">{{ $label }}</span>@endforeach</div></div></div></div>
</div>

<div class="row g-3">
<div class="col-lg-5">
    <div class="card mb-3">
        <div class="card-header"><h2 class="h6 mb-0">Thông tin liên hệ</h2></div>
        <div class="card-body">
            <dl class="row mb-0 small">
                <dt class="col-5">Số điện thoại</dt><dd class="col-7">{{ $customer['phone'] }} <span class="text-muted">(chưa có xác minh SĐT)</span></dd>
                <dt class="col-5">Email</dt><dd class="col-7">{{ $customer['email'] }} @if($emailVerified)<span class="badge bg-success-subtle text-success-emphasis">Đã xác minh</span>@else<span class="badge bg-warning-subtle text-warning-emphasis">Chưa xác minh</span>@endif</dd>
                <dt class="col-5">Ngày sinh</dt><dd class="col-7">{{ $fullContact ? \App\Support\VnDate::show($birthday) : ($birthday ? 'Đã có (ẩn)' : '—') }}</dd>
                <dt class="col-5">Nhận quảng cáo</dt><dd class="col-7">Email: {{ $customer['marketing_email'] ? 'Có' : 'Không' }} · SMS: {{ $customer['marketing_sms'] ? 'Có' : 'Không' }}@if($consentAt)<div class="text-muted">Đồng ý lúc {{ \App\Support\VnDate::show($consentAt) }}</div>@endif</dd>
                @if($lockedUntil || $failedLogins > 0)
                <dt class="col-5">Đăng nhập website</dt><dd class="col-7">
                    @if($lockedUntil)<span class="badge bg-warning-subtle text-warning-emphasis"><i class="bi bi-lock-fill me-1"></i>Khóa tạm đến {{ $lockedUntil->format('H:i') }}</span>
                    <div class="text-muted">Khách nhập sai mật khẩu {{ $failedLogins }} lần. Hết giờ sẽ tự mở.</div>
                    @else<span class="badge bg-secondary-subtle text-secondary-emphasis">Nhập sai mật khẩu {{ $failedLogins }} lần</span>
                    <div class="text-muted">Chưa bị khóa, khách vẫn đăng nhập được.</div>@endif
                    @if($canEdit && ! $mergedInto)
                    <form method="post" action="{{ route('e01.customers.unlock-login', $customer['id']) }}" class="mt-2">
                        @csrf
                        <button class="btn btn-sm btn-outline-primary" type="submit">Mở khóa đăng nhập</button>
                    </form>
                    @endif
                </dd>
                @endif
            </dl>
            @unless($fullContact)<div class="small text-muted mt-2">Liên hệ được che theo quyền của bạn.</div>@endunless
        </div>
    </div>

    @if($canEdit && ! $mergedInto)
    <div class="card mb-3">
        <div class="card-header"><h2 class="h6 mb-0">Sửa thông tin</h2></div>
        <div class="card-body">
            <form method="post" action="{{ route('e01.customers.update', $customer['id']) }}" class="row g-2">
                @csrf @method('PUT')
                <div class="col-12"><label class="form-label small" for="u-name">Họ tên</label><input class="form-control form-control-sm" id="u-name" name="name" value="{{ $raw->name }}" maxlength="80" required></div>
                <div class="col-6"><label class="form-label small" for="u-phone">Số điện thoại</label><input class="form-control form-control-sm" id="u-phone" name="phone" value="{{ $raw->phone }}" maxlength="25"></div>
                <div class="col-6"><label class="form-label small" for="u-email">Email</label><input class="form-control form-control-sm" id="u-email" type="email" name="email" value="{{ $raw->email }}" maxlength="160" required></div>
                <div class="col-6"><label class="form-label small" for="u-birthday">Ngày sinh</label><input class="form-control form-control-sm" id="u-birthday" type="date" name="birthday" value="{{ $raw->birthday }}"></div>
                <div class="col-6 d-flex align-items-end"><div class="form-check small"><input class="form-check-input" type="checkbox" id="u-purpose" name="birthday_purpose" value="1"><label class="form-check-label" for="u-purpose">Khách đồng ý cho ngày sinh (ưu đãi sinh nhật)</label></div></div>
                <div class="col-12"><button class="btn btn-sm btn-primary" type="submit">Lưu thay đổi</button> <span class="small text-muted">Đổi email sẽ cần khách xác minh lại.</span></div>
            </form>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-header"><h2 class="h6 mb-0">Đồng ý nhận quảng cáo</h2></div>
        <div class="card-body">
            <form method="post" action="{{ route('e01.customers.consent', $customer['id']) }}" class="row g-2">
                @csrf
                <div class="col-6"><select class="form-select form-select-sm" name="channel" aria-label="Kênh">@foreach($consentChannels as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
                <div class="col-6"><select class="form-select form-select-sm" name="action" aria-label="Thao tác"><option value="grant">Ghi nhận đồng ý</option><option value="withdraw">Thu hồi đồng ý</option></select></div>
                <div class="col-7"><select class="form-select form-select-sm" name="source" aria-label="Nguồn">@foreach($consentSources as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
                <div class="col-5"><input class="form-control form-control-sm" name="version" maxlength="30" placeholder="Phiên bản chính sách" required></div>
                <div class="col-12"><button class="btn btn-sm btn-outline-primary" type="submit">Lưu</button></div>
            </form>
        </div>
    </div>
    @endif

    <div class="card mb-3">
        <div class="card-header"><h2 class="h6 mb-0">Nhãn &amp; nhóm</h2></div>
        <div class="card-body">
            <div class="mb-2">@forelse($customer['tags'] as $tag)<span class="badge bg-light text-dark border me-1">{{ $tag }}</span>@empty<span class="text-muted small">Chưa có nhãn.</span>@endforelse</div>
            @if($canEdit && ! $mergedInto)
            <form method="post" action="{{ route('e01.customers.tags', $customer['id']) }}" class="d-flex gap-2 mb-2">
                @csrf
                <input class="form-control form-control-sm" name="tags" value="{{ implode(', ', $customer['tags']) }}" placeholder="VD: khách văn phòng, thích ít đá">
                <button class="btn btn-sm btn-outline-primary" type="submit">Lưu nhãn</button>
            </form>
            <div class="small text-muted mb-2">Chỉ dùng nhãn nghiệp vụ; không ghi sức khỏe, tôn giáo, chính trị, giấy tờ, thu nhập.</div>
            @endif
            <div class="small">Nhóm: @forelse($memberOf as $g)<span class="badge bg-secondary-subtle text-secondary-emphasis me-1">{{ $g->name }}</span>@empty<span class="text-muted">Chưa thuộc nhóm tĩnh nào.</span>@endforelse</div>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-header"><h2 class="h6 mb-0">Món yêu thích</h2></div>
        <div class="card-body small">
            @if(empty($favorites['frequent']) && empty($favorites['saved']))
                <div class="text-center text-muted"><strong>Chưa có dữ liệu</strong></div>
            @else
                <div class="fw-semibold">Mua nhiều nhất</div>
                <ul class="mb-2">@forelse($favorites['frequent'] as $f)<li>{{ $f['name'] }} — {{ $f['quantity'] }} lần</li>@empty<li class="text-muted">—</li>@endforelse</ul>
                <div class="fw-semibold">Khách tự lưu</div>
                <ul class="mb-0">@forelse($favorites['saved'] as $f)<li>{{ $f['name'] }}</li>@empty<li class="text-muted">—</li>@endforelse</ul>
            @endif
        </div>
    </div>
</div>

<div class="col-lg-7">
    <div class="card mb-3">
        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
            <h2 class="h6 mb-0">Chi tiêu theo kỳ</h2>
            <form method="get" action="{{ route('e01.customers.show', $customer['id']) }}" class="d-flex gap-2">
                <input class="form-control form-control-sm" type="date" name="from" value="{{ $period['from'] }}" aria-label="Từ ngày">
                <input class="form-control form-control-sm" type="date" name="to" value="{{ $period['to'] }}" aria-label="Đến ngày">
                <button class="btn btn-sm btn-outline-secondary" type="submit">Xem</button>
            </form>
        </div>
        <div class="card-body small">
            @if($period['stats'])
                {{ $period['stats']['orders_count'] }} đơn hợp lệ · chi tiêu thuần {{ \App\Domains\Shared\MoneyService::formatVnd($period['stats']['net_spend']) }} (đã trừ hoàn {{ \App\Domains\Shared\MoneyService::formatVnd($period['stats']['refund_total']) }})
            @else
                <span class="text-muted">Chọn kỳ để xem chi tiêu thuần trừ hoàn trong kỳ.</span>
            @endif
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-header"><h2 class="h6 mb-0">Lịch sử mua hàng</h2></div>
        @if(empty($history))
            <div class="card-body text-center text-muted py-4"><strong>Chưa có dữ liệu</strong><div class="small">Khách chưa có đơn hàng.</div></div>
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th class="ps-3">Đơn</th><th>Ngày</th><th>Trạng thái</th><th class="text-end">Phải trả</th><th class="text-end">Hoàn</th><th class="text-end pe-3">Thuần</th></tr></thead>
                    <tbody>
                    @foreach($history as $order)
                        <tr class="{{ $order['valid'] ? '' : 'text-muted' }}">
                            <td class="ps-3">{{ $order['code'] }}</td>
                            <td class="small">{{ \App\Support\VnDate::show($order['date']) }}</td>
                            <td class="small">{{ $order['status_label'] }}@unless($order['valid']) <span class="badge bg-light text-dark border">không tính</span>@endunless</td>
                            <td class="text-end">{{ \App\Domains\Shared\MoneyService::formatVnd($order['payable']) }}</td>
                            <td class="text-end">@if($order['revenue_refunds'] > 0)-{{ \App\Domains\Shared\MoneyService::formatVnd($order['revenue_refunds']) }}@else—@endif</td>
                            <td class="text-end pe-3 fw-semibold">{{ \App\Domains\Shared\MoneyService::formatVnd($order['net']) }}</td>
                        </tr>
                        @foreach($order['refunds'] as $refund)
                            <tr class="small text-muted"><td class="ps-4" colspan="6">↳ Hoàn #{{ $refund['id'] }}: {{ \App\Domains\Shared\MoneyService::formatVnd($refund['amount']) }} — {{ $refund['reason'] }} ({{ \App\Support\VnDate::show($refund['created_at']) }})</td></tr>
                        @endforeach
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <div class="card mb-3">
        <div class="card-header"><h2 class="h6 mb-0">Lịch sử điểm (chỉ xem; cộng trừ điểm ở mục Thành viên & điểm)</h2></div>
        @if($pointHistory->isEmpty())
            <div class="card-body text-center text-muted py-3"><strong>Chưa có dữ liệu</strong></div>
        @else
            <ul class="list-group list-group-flush small">
                @foreach($pointHistory as $p)<li class="list-group-item d-flex justify-content-between"><span>{{ $p->note ?? $p->kind }}</span><span class="{{ $p->points < 0 ? 'text-danger' : 'text-success' }}">{{ $p->points > 0 ? '+' : '' }}{{ $p->points }}</span></li>@endforeach
            </ul>
        @endif
    </div>

    <div class="card">
        <div class="card-header"><h2 class="h6 mb-0">Ghi chú phục vụ</h2></div>
        <div class="card-body">
            @if($canEdit && ! $mergedInto)
                <form method="post" action="{{ route('e01.customers.notes', $customer['id']) }}" class="row g-2 mb-3">
                    @csrf
                    <div class="col-md-3"><select class="form-select form-select-sm" name="kind" aria-label="Loại ghi chú">@foreach($noteKinds as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
                    <div class="col-md-7"><input class="form-control form-control-sm" name="note" maxlength="1000" required placeholder="Chỉ ghi thông tin cần cho phục vụ"></div>
                    <div class="col-md-2"><button class="btn btn-sm btn-outline-primary w-100" type="submit">Thêm</button></div>
                </form>
            @endif
            @if($legacyNote)<div class="small mb-2"><span class="text-muted">Ghi chú cũ:</span> {{ $legacyNote }}</div>@endif
            @if(empty($notes))
                <div class="text-center text-muted small"><strong>Chưa có dữ liệu</strong></div>
            @else
                <ul class="list-unstyled small mb-0">
                    @foreach($notes as $note)<li class="mb-2"><span class="badge bg-light text-dark border">{{ $noteKinds[$note->kind] ?? $note->kind }}</span> {{ $note->note }} <span class="text-muted">— {{ $note->staff_name ?? 'Nhân viên' }}, {{ \App\Support\VnDate::show($note->created_at) }}</span></li>@endforeach
                </ul>
            @endif
        </div>
    </div>
</div>
</div>
@endsection
