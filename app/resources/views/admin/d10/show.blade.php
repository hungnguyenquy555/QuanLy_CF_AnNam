@extends('layouts.metis')
@section('title', 'Công nợ #'.$debt->id.' · '.$shop['shop_name'])
@section('topbar', 'Quản lý công nợ')

@section('content')
<x-page-header
    :title="'Công nợ #'.$debt->id.' · '.$debt->party_name"
    :subtitle="$debt->kind_label.' · '.$debt->status_label.' · Chứng từ: '.$debt->note"
    :back="['url' => route('d10.index'), 'label' => 'Về danh sách công nợ']"
/>

<div class="row g-3 mb-4">
    <div class="col-md-3"><div class="card h-100"><div class="card-body"><div class="text-muted small">Số phát sinh</div><div class="h5 mb-0">{{ $debt->amount_formatted }}</div></div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body"><div class="text-muted small">Đã thanh toán</div><div class="h5 mb-0">{{ $debt->paid_formatted }}</div></div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body"><div class="text-muted small">Dư nợ còn lại</div><div class="h5 mb-0">{{ $debt->remaining_formatted }}</div></div></div></div>
    <div class="col-md-3"><div class="card h-100"><div class="card-body">
        <div class="text-muted small">Hạn thanh toán</div>
        <div class="h5 mb-0">{{ \App\Support\VnDate::show($debt->due_on ?? null, 'Chưa đặt') }}</div>
        @if($debt->overdue_days > 0)<span class="badge bg-danger-subtle text-danger-emphasis">Quá hạn {{ $debt->overdue_days }} ngày</span>@endif
    </div></div></div>
</div>

<div class="row g-3 mb-4">
    @if($debt->status === 'pending_approval' && $canApprove)
        <div class="col-md-6"><div class="card h-100"><div class="card-header"><h2 class="h6 mb-0">Duyệt công nợ</h2></div><div class="card-body d-flex gap-2 flex-wrap">
            <form method="post" action="{{ route('d10.debts.approve', $debt->id) }}">@csrf<button class="btn btn-success" type="submit">Duyệt</button></form>
            <form method="post" action="{{ route('d10.debts.reject', $debt->id) }}" class="d-flex gap-2">@csrf
                <input class="form-control" name="reason" required maxlength="255" placeholder="Lý do từ chối">
                <button class="btn btn-outline-danger" type="submit">Từ chối</button>
            </form>
        </div></div></div>
    @endif

    @if($debt->status === 'open')
        <div class="col-md-6"><div class="card h-100"><div class="card-header"><h2 class="h6 mb-0">Ghi nhận thanh toán</h2></div><div class="card-body">
            <form method="post" action="{{ route('d10.debts.pay', $debt->id) }}" class="row g-2">
                @csrf
                <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <div class="col-md-4"><label class="form-label" for="pay-amount">Số tiền (VND)</label>
                    <input class="form-control" id="pay-amount" type="number" name="amount" min="1" max="{{ $debt->remaining }}" step="1" required></div>
                <div class="col-md-4"><label class="form-label" for="pay-method">Hình thức</label>
                    <select class="form-select" id="pay-method" name="method">@foreach($methods as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></div>
                <div class="col-md-4"><label class="form-label" for="pay-note">Ghi chú</label>
                    <input class="form-control" id="pay-note" name="note" maxlength="255"></div>
                <div class="col-12"><button class="btn btn-primary" type="submit">Ghi nhận thanh toán</button>
                    <span class="small text-muted ms-2">Tối đa {{ $debt->remaining_formatted }}. Tiền mặt tự tính vào két của ca đang mở; Sổ quỹ và phiếu thu/chi được ghi tự động.</span></div>
            </form>
        </div></div></div>
    @endif

    @if(in_array($debt->status, ['open', 'pending_approval'], true))
        <div class="col-md-6"><div class="card h-100"><div class="card-header"><h2 class="h6 mb-0">Thời hạn thanh toán</h2></div><div class="card-body">
            <form method="post" action="{{ route('d10.debts.due-date', $debt->id) }}" class="row g-2">
                @csrf
                <div class="col-md-4"><label class="form-label" for="due-on">Hạn mới</label><input class="form-control" id="due-on" type="date" name="due_on" value="{{ $debt->due_on }}"></div>
                <div class="col-md-3"><label class="form-label" for="due-term">Hoặc số ngày</label><input class="form-control" id="due-term" type="number" name="term_days" min="0" max="365"></div>
                <div class="col-md-5"><label class="form-label" for="due-reason">Lý do</label><input class="form-control" id="due-reason" name="reason" required maxlength="255"></div>
                <div class="col-12"><button class="btn btn-outline-primary" type="submit">Lưu hạn thanh toán</button></div>
            </form>
            @if($debt->paid_amount === 0)
                <hr>
                <form method="post" action="{{ route('d10.debts.cancel', $debt->id) }}" class="d-flex gap-2">@csrf
                    <input class="form-control" name="reason" required maxlength="255" placeholder="Lý do hủy (ghi nhầm)">
                    <button class="btn btn-outline-danger" type="submit">Hủy khoản</button>
                </form>
            @endif
        </div></div></div>
    @endif
</div>

<div class="card">
    <div class="card-header"><h2 class="h6 mb-0">Lịch sử công nợ</h2></div>
    @if(empty($history))
        <div class="card-body text-center text-muted py-5"><strong>Chưa có dữ liệu</strong></div>
    @else
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th class="ps-3">Thời điểm</th><th>Nghiệp vụ</th><th class="text-end">Số tiền</th><th>Người thực hiện</th><th>Ghi chú</th><th class="pe-3"></th></tr></thead>
                <tbody>
                @foreach($history as $event)
                    <tr>
                        <td class="ps-3 small text-nowrap">{{ \App\Support\VnDate::show($event['at']) }}</td>
                        <td>{{ $event['label'] }}</td>
                        <td class="text-end">{{ $event['amount'] !== null ? \App\Domains\Shared\MoneyService::formatVnd($event['amount']) : '—' }}</td>
                        <td>{{ $event['actor'] ?? '—' }}</td>
                        <td class="small">{{ $event['note'] ?? '' }}</td>
                        <td class="pe-3 text-end">
                            @if($event['reversible'])
                                <form method="post" action="{{ route('d10.debts.payments.reverse', [$debt->id, $event['payment_id']]) }}" class="d-flex gap-1">@csrf
                                    <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                    <input class="form-control form-control-sm" name="reason" required maxlength="255" placeholder="Lý do đảo">
                                    <button class="btn btn-sm btn-outline-danger" type="submit">Đảo</button>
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
@endsection
