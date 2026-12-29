@extends('layouts.metis')
@section('title', 'Phiếu '.$invoice->invoice_code.' · '.$shop['shop_name'])
@section('topbar', 'Chi tiết phiếu')

@section('content')
<x-page-header title="Phiếu {{ $invoice->invoice_code }}" subtitle="Bản đã chốt của đơn #{{ $invoice->order_id }}, không sửa được" :back="['url' => route('b05.index'), 'label' => 'Danh sách']">
</x-page-header>

@if(session('status'))<div class="alert alert-success">{{ session('status') }}</div>@endif

<div class="row g-3">
    <div class="col-lg-7">
        <div class="card mb-3"><div class="card-body">
            <p class="mb-1">Số phiếu POS: <strong>{{ $payload['receipt_number'] ?? '—' }}</strong></p>
            <p class="mb-1">Trạng thái: <strong>{{ $invoice->status === 'issued' ? 'Đang hiệu lực' : 'Đã thay thế' }}</strong></p>
            <p class="mb-1">Tổng thanh toán: <strong>{{ number_format((int) ($payload['summary']['payable'] ?? 0), 0, ',', '.') }} ₫</strong></p>
            <p class="mb-1">Hóa đơn điện tử: <strong>{{ $invoice->einvoice_status ?: 'Chưa gửi' }}</strong>@if($invoice->einvoice_ref) · Mã tham chiếu {{ $invoice->einvoice_ref }}@endif</p>
            <p class="mb-1">Email: {{ $invoice->emailed_to ? $invoice->emailed_to.' ('.\App\Support\VnDate::show($invoice->emailed_at).')' : 'Chưa gửi' }}</p>
            <p class="mb-0 small text-muted">Phiếu POS không phải hóa đơn điện tử pháp lý.</p>
            <a class="btn btn-sm btn-outline-primary mt-2" target="_blank" href="{{ route('b05.receipt', $invoice->id) }}">Xem / In / Lưu PDF</a>
        </div></div>

        <div class="card"><div class="card-header">Lệnh in</div>
            <ul class="list-group list-group-flush">
            @forelse($jobs as $job)
                <li class="list-group-item small">#{{ $job->id }} · {{ $job->job_type === 'receipt_reprint' ? 'In lại' : 'In lần đầu' }} · {{ $job->printer_name }} · {{ $job->paper_mm }}mm · {{ ['queued' => 'Chưa in ra máy', 'printed' => 'Đã in', 'failed' => 'Lỗi'][$job->status] ?? $job->status }}</li>
            @empty
                <li class="list-group-item small text-muted">Chưa có dữ liệu</li>
            @endforelse
            </ul>
        </div>
    </div>
    <div class="col-lg-5">
        @if($canIssue && $invoice->status === 'issued')
        <div class="card mb-3"><div class="card-body">
            <form method="post" action="{{ route('b05.print', $invoice->id) }}" class="row g-2">
                @csrf
                <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                @unless(\App\Domains\Pos\Services\B05_Invoice\LanPrinter::enabled())
                <div class="col-6"><label class="form-label small" for="pj-printer">Máy in</label><input class="form-control form-control-sm" id="pj-printer" name="printer_name" maxlength="80" placeholder="default"></div>
                <div class="col-6"><label class="form-label small" for="pj-paper">Khổ giấy</label><select class="form-select form-select-sm" id="pj-paper" name="paper_mm"><option value="80">80mm</option><option value="58">58mm</option></select></div>
                @endunless
                <div class="col-12"><button class="btn btn-sm btn-primary" type="submit">{{ $jobs->isEmpty() ? 'In phiếu' : 'In lại phiếu' }}</button></div>
            </form>
        </div></div>
        <div class="card mb-3"><div class="card-body">
            <form method="post" action="{{ route('b05.email', $invoice->id) }}" class="row g-2">
                @csrf
                <div class="col-12"><label class="form-label small" for="em-to">Gửi email</label><input type="email" class="form-control form-control-sm" id="em-to" name="email" required maxlength="160"></div>
                <div class="col-12 form-check ms-2"><input class="form-check-input" type="checkbox" id="em-ok" name="confirm_address" value="1" required><label class="form-check-label small" for="em-ok">Tôi đã xác nhận địa chỉ email</label></div>
                <div class="col-12"><button class="btn btn-sm btn-outline-primary" type="submit">Gửi</button></div>
            </form>
        </div></div>
        @endif
        @if($canReplace && $invoice->status === 'issued')
        <div class="card mb-3"><div class="card-body">
            <form method="post" action="{{ route('b05.replace', $invoice->id) }}" class="row g-2">
                @csrf
                <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <div class="col-12"><label class="form-label small" for="rp-reason">Lý do thay thế phiếu</label><input class="form-control form-control-sm" id="rp-reason" name="reason" required maxlength="255"></div>
                <div class="col-12"><button class="btn btn-sm btn-outline-warning" type="submit">Phát hành phiếu thay thế</button></div>
            </form>
        </div></div>
        @endif
        @if($canFinance)
        <div class="card mb-3"><div class="card-body">
            <strong>Hóa đơn điện tử</strong>
            @if($providerConfigured)
                <form method="post" action="{{ route('b05.einvoice', $invoice->id) }}" class="mt-2">@csrf
                    <button class="btn btn-sm btn-outline-primary" type="submit">{{ $invoice->einvoice_status === 'success' ? 'Đã phát hành' : 'Gửi / thử lại phát hành' }}</button></form>
            @else
                <p class="small text-muted mb-0">Chưa kết nối nhà cung cấp hóa đơn điện tử.</p>
            @endif
        </div></div>
        @endif
        <div class="card"><div class="card-header">Chuỗi phiếu của đơn</div>
            <ul class="list-group list-group-flush">
            @foreach($lineage as $row)
                <li class="list-group-item small"><a href="{{ route('b05.show', $row->id) }}">{{ $row->invoice_code }}</a> · {{ $row->status === 'issued' ? 'Hiệu lực' : 'Đã thay thế' }}@if($row->adjusted_from_id) · thay thế phiếu #{{ $row->adjusted_from_id }}@endif</li>
            @endforeach
            </ul>
        </div>
    </div>
</div>
@endsection