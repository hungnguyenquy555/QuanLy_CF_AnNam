@extends('layouts.metis')
@section('title', 'Kiểm đếm tiền mặt · '.$shop['shop_name'])
@section('topbar', 'Sổ quỹ & dòng tiền')

@section('content')
@php
    $vnd = fn (int $amount): string => \App\Domains\Shared\MoneyService::formatVnd($amount);
@endphp

<x-page-header title="Đối soát tiền mặt" subtitle="So số dư sổ quỹ với tiền thực đếm. Đối soát không tự sửa tiền; chênh lệch tạo yêu cầu xử lý." />

@if($canManage)
    @include('admin.d09._nav')
@endif

<div class="card mb-4">
    <div class="card-header fw-semibold">Ghi nhận kiểm đếm</div>
    <div class="card-body">
        @if($accounts->isEmpty())
            <div class="text-center text-muted py-4"><strong>Chưa có dữ liệu</strong><div class="small">Chưa có quỹ tiền mặt nào đang dùng.</div></div>
        @else
            <form class="row g-2" method="post" action="{{ route('d09.cash.store') }}">@csrf
                <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <div class="col-md-4"><label class="form-label small">Quỹ tiền mặt</label>
                    <select class="form-select form-select-sm" name="account_id">
                        @foreach($accounts as $account)
                            <option value="{{ $account->id }}">{{ $account->name }}@if($canManage) — sổ: {{ $vnd((int) $account->balance) }}@endif</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3"><label class="form-label small">Tiền thực đếm (₫)</label><input class="form-control form-control-sm" type="number" min="0" step="1" name="counted" required></div>
                <div class="col-md-3"><label class="form-label small">Ghi chú</label><input class="form-control form-control-sm" name="note" maxlength="255"></div>
                <div class="col-md-2 d-flex align-items-end"><button class="btn btn-sm btn-primary w-100" type="submit">Ghi nhận</button></div>
            </form>
            @unless($canManage)
                <div class="small text-muted mt-2">Thu ngân kiểm đếm mù: số dư sổ và chênh lệch chỉ hiển thị cho Chủ quán/Kế toán.</div>
            @endunless
        @endif
    </div>
</div>

@if($canManage)
<div class="card">
    <div class="card-header fw-semibold">Lần kiểm đếm gần đây</div>
    <div class="card-body p-0">
        @if($cases->isEmpty())
            <div class="text-center text-muted py-4"><strong>Chưa có dữ liệu</strong></div>
        @else
            <table class="table table-sm mb-0">
                <thead><tr><th>Hồ sơ</th><th>Thời điểm</th><th>Quỹ</th><th class="text-end">Sổ</th><th class="text-end">Thực đếm</th><th class="text-end">Chênh lệch</th><th>Người đếm</th><th>Trạng thái</th></tr></thead>
                <tbody>
                @foreach($cases as $case)
                    <tr>
                        <td>#{{ $case->id }}</td><td class="small">{{ \App\Support\VnDate::show($case->created_at) }}</td><td>{{ $case->data['account_name'] ?? '' }}</td>
                        <td class="text-end">{{ $vnd((int) ($case->data['book_balance'] ?? 0)) }}</td>
                        <td class="text-end">{{ $vnd((int) ($case->data['counted'] ?? 0)) }}</td>
                        <td class="text-end {{ (int) ($case->data['difference'] ?? 0) !== 0 ? 'text-danger fw-semibold' : '' }}">{{ $vnd((int) ($case->data['difference'] ?? 0)) }}</td>
                        <td class="small">{{ $case->user_name }}</td>
                        <td>{{ ['open' => 'Chờ xử lý', 'matched' => 'Khớp', 'resolved' => 'Đã xử lý'][$case->status] ?? $case->status }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </div>
</div>
@endif
@endsection
