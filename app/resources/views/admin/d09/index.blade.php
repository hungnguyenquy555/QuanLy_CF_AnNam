@extends('layouts.metis')
@section('title', 'Sổ quỹ & dòng tiền · '.$shop['shop_name'])
@section('topbar', 'Sổ quỹ & dòng tiền (D09)')

@section('content')
@php
    $vnd = fn (int $amount): string => \App\Domains\Shared\MoneyService::formatVnd($amount);
    $kinds = \App\Domains\Management\Services\D09_Cashbook\CashbookLedgerService::KINDS;
@endphp

<x-page-header title="Sổ quỹ & dòng tiền (D09)" subtitle="Số dư tính từ sổ quỹ: phiếu thu chi D08, thanh toán/hoàn tiền POS, két ca bán hàng và chuyển quỹ — mỗi giao dịch chỉ tính một lần.">
    <a class="btn btn-outline-secondary" href="{{ route('d09.export') }}"><i class="bi bi-download me-1"></i> Xuất sổ quỹ</a>
</x-page-header>

@include('admin.d09._nav')

@if($lowBalance->isNotEmpty())
    <div class="alert alert-warning d-flex justify-content-between align-items-center">
        <div><i class="bi bi-exclamation-triangle me-2"></i><strong>Cảnh báo số dư thấp:</strong>
            @foreach($lowBalance as $account){{ $account->name }} ({{ $vnd((int) $account->balance) }} &lt; {{ $vnd((int) $account->low_balance_threshold) }})@if(! $loop->last), @endif @endforeach
        </div>
        <form method="post" action="{{ route('d09.alerts.notify') }}">@csrf<button class="btn btn-sm btn-warning" type="submit">Gửi thông báo</button></form>
    </div>
@endif

<div class="row g-3 mb-4">
    <div class="col-md-4"><div class="card h-100"><div class="card-body">
        <div class="small text-muted">Tổng số dư mọi quỹ (theo sổ)</div>
        <div class="fs-4 fw-bold">{{ $vnd((int) $total) }}</div>
        <div class="small text-muted">Chuyển nội bộ không làm thay đổi tổng này.</div>
    </div></div></div>
    <div class="col-md-8"><div class="card h-100"><div class="card-body">
        <div class="small text-muted mb-1">Quy ước nguồn POS</div>
        <div class="small">Thu/hoàn tiền mặt và két ca ghi vào quỹ mã <code>cash</code>; chuyển khoản/thẻ/ví ghi vào quỹ mã <code>bank</code>. Phiếu D08 ghi đúng quỹ đã chọn.</div>
        @if(! $accounts->contains('code', 'cash') || ! $accounts->contains('code', 'bank'))
            <form class="mt-2" method="post" action="{{ route('d09.accounts.defaults') }}">@csrf
                <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <button class="btn btn-sm btn-outline-primary" type="submit">Khởi tạo quỹ mặc định (cash, bank)</button>
            </form>
        @endif
    </div></div></div>
</div>

<div class="card mb-4">
    <div class="card-header fw-semibold">Quỹ tiền mặt & tài khoản ngân hàng</div>
    <div class="card-body p-0">
        @if($accounts->isEmpty() && $undeclared === [])
            <div class="text-center text-muted py-5"><i class="bi bi-safe fs-2 d-block mb-2"></i><strong>Chưa có dữ liệu</strong><div class="small">Chưa khai báo quỹ nào và chưa phát sinh giao dịch.</div></div>
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Mã</th><th>Tên quỹ</th><th>Loại</th><th>Ngân hàng / Số TK</th><th>Cơ sở</th><th>Phụ trách</th><th class="text-end">Số dư sổ</th><th class="text-end">Ngưỡng</th><th>Đầu kỳ</th><th></th></tr></thead>
                    <tbody>
                    @foreach($accounts as $account)
                        <tr class="{{ $account->active ? '' : 'text-muted' }}">
                            <td><code>{{ $account->code }}</code></td>
                            <td>{{ $account->name }} @unless($account->active)<span class="badge text-bg-secondary">Ngừng</span>@endunless</td>
                            <td>{{ $kinds[$account->kind] ?? $account->kind }}</td>
                            <td>{{ $account->bank_name ?? '—' }} {{ $account->account_number_masked ?? '' }}</td>
                            <td>{{ $account->branch_name ?? '—' }}</td>
                            <td>{{ $account->custodian_name ?? '—' }}</td>
                            <td class="text-end fw-semibold {{ $account->is_low ? 'text-danger' : '' }}">{{ $vnd((int) $account->balance) }}</td>
                            <td class="text-end">{{ (int) $account->low_balance_threshold > 0 ? $vnd((int) $account->low_balance_threshold) : '—' }}</td>
                            <td class="small">
                                @if($account->opening_posted)
                                    <span class="badge bg-success-subtle text-success-emphasis">Đã ghi sổ {{ $vnd((int) $account->opening_balance) }}</span>
                                @elseif($account->opening_request)
                                    <span class="badge bg-warning-subtle text-warning-emphasis">Chờ duyệt {{ $vnd((int) $account->opening_request['amount']) }}</span>
                                    @if($isOwner || (int) $account->opening_request['requested_by'] !== $actorId)
                                        <form class="d-inline" method="post" action="{{ route('d09.opening.decide', $account->id) }}">@csrf
                                            <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                                            <button class="btn btn-link btn-sm p-0" name="decision" value="approve">Duyệt</button> ·
                                            <button class="btn btn-link btn-sm p-0 text-danger" name="decision" value="reject">Từ chối</button>
                                        </form>
                                    @endif
                                @else
                                    <form class="d-flex gap-1" method="post" action="{{ route('d09.opening.request', $account->id) }}">@csrf
                                        <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                                        <input class="form-control form-control-sm" style="width:7rem" type="number" min="0" step="1" name="amount" placeholder="Số dư" required>
                                        <input class="form-control form-control-sm" style="width:11rem" type="datetime-local" name="occurred_at" required>
                                        <button class="btn btn-sm btn-outline-primary" type="submit">Đề nghị</button>
                                    </form>
                                @endif
                            </td>
                            <td>
                                <details>
                                    <summary class="small">Sửa</summary>
                                    <form class="mt-1" method="post" action="{{ route('d09.accounts.update', $account->id) }}" style="min-width:14rem">@csrf
                                        <input class="form-control form-control-sm mb-1" name="name" value="{{ $account->name }}" required>
                                        @if($account->kind === 'bank')
                                            <input class="form-control form-control-sm mb-1" name="bank_name" value="{{ $account->bank_name }}" placeholder="Ngân hàng" required>
                                            <input class="form-control form-control-sm mb-1" name="account_number" placeholder="Số tài khoản mới (lưu dạng che)">
                                        @endif
                                        <select class="form-select form-select-sm mb-1" name="custodian_id"><option value="">— Người phụ trách —</option>
                                            @foreach($users as $user)<option value="{{ $user->id }}" @selected($account->custodian_id === $user->id)>{{ $user->name }}</option>@endforeach
                                        </select>
                                        <input class="form-control form-control-sm mb-1" type="number" min="0" step="1" name="low_balance_threshold" value="{{ (int) $account->low_balance_threshold }}" placeholder="Ngưỡng cảnh báo">
                                        <select class="form-select form-select-sm mb-1" name="active"><option value="1" @selected($account->active)>Đang dùng</option><option value="0" @selected(! $account->active)>Ngừng</option></select>
                                        <button class="btn btn-sm btn-primary w-100" type="submit">Lưu</button>
                                    </form>
                                </details>
                            </td>
                        </tr>
                    @endforeach
                    @foreach($undeclared as $code => $balance)
                        <tr class="table-warning"><td><code>{{ $code }}</code></td><td colspan="5">Quỹ chưa khai báo (đã có giao dịch)</td><td class="text-end">{{ $vnd((int) $balance) }}</td><td colspan="3"></td></tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>

<div class="card">
    <div class="card-header fw-semibold">Thêm quỹ / tài khoản</div>
    <div class="card-body">
        <form class="row g-2" method="post" action="{{ route('d09.accounts.store') }}">@csrf
            <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
            <div class="col-md-2"><input class="form-control form-control-sm" name="code" placeholder="Mã (vd: cash2)" required></div>
            <div class="col-md-3"><input class="form-control form-control-sm" name="name" placeholder="Tên quỹ" required></div>
            <div class="col-md-2"><select class="form-select form-select-sm" name="kind">@foreach($kinds as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></div>
            <div class="col-md-2"><input class="form-control form-control-sm" name="bank_name" placeholder="Ngân hàng"></div>
            <div class="col-md-3"><input class="form-control form-control-sm" name="account_number" placeholder="Số tài khoản (chỉ lưu 4 số cuối)"></div>
            <div class="col-md-3"><select class="form-select form-select-sm" name="custodian_id"><option value="">— Người phụ trách —</option>@foreach($users as $user)<option value="{{ $user->id }}">{{ $user->name }}</option>@endforeach</select></div>
            <div class="col-md-3"><input class="form-control form-control-sm" type="number" min="0" step="1" name="low_balance_threshold" placeholder="Ngưỡng cảnh báo số dư"></div>
            <div class="col-md-2"><button class="btn btn-sm btn-primary w-100" type="submit">Thêm quỹ</button></div>
        </form>
    </div>
</div>
@endsection
