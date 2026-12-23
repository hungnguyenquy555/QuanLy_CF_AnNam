@extends('layouts.metis')
@section('title', 'Đối soát chuyển khoản · '.$shop['shop_name'])
@section('topbar', 'Sổ quỹ & dòng tiền')

@section('content')
@php
    $vnd = fn (int $amount): string => \App\Domains\Shared\MoneyService::formatVnd($amount);
@endphp

<x-page-header title="Đối soát chuyển khoản" subtitle="So giao dịch sổ của tài khoản ngân hàng với sao kê. Ưu tiên khớp mã tham chiếu, sau đó số tiền và ngày (±2 ngày)." />

@include('admin.d09._nav')

<div class="card mb-4">
    <div class="card-body">
        @if($accounts->isEmpty())
            <div class="text-center text-muted py-4"><strong>Chưa có dữ liệu</strong><div class="small">Chưa có tài khoản ngân hàng nào đang dùng.</div></div>
        @else
            <form class="row g-2" method="post" action="{{ route('d09.bank.store') }}" enctype="multipart/form-data">@csrf
                <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <div class="col-md-4"><label class="form-label small">Tài khoản</label><select class="form-select form-select-sm" name="account_id">@foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->name }} {{ $a->account_number_masked }}</option>@endforeach</select></div>
                <div class="col-md-2"><label class="form-label small">Từ ngày</label><input class="form-control form-control-sm" type="date" name="from_date" value="{{ now()->startOfMonth()->toDateString() }}" required></div>
                <div class="col-md-2"><label class="form-label small">Đến ngày</label><input class="form-control form-control-sm" type="date" name="to_date" value="{{ now()->toDateString() }}" required></div>
                <div class="col-md-4"><label class="form-label small">Tệp sao kê CSV (tùy chọn)</label><input class="form-control form-control-sm" type="file" name="statement_file" accept=".csv,.txt"></div>
                <div class="col-12"><label class="form-label small">Sao kê — mỗi dòng: <code>YYYY-MM-DD;số tiền;mã tham chiếu</code> (tiền ra ghi số âm)</label>
                    <textarea class="form-control form-control-sm font-monospace" name="statement" rows="5" placeholder="2026-12-01;250000;FT123456&#10;2026-12-02;-1000000;CK chuyen quy"></textarea></div>
                <div class="col-md-3"><button class="btn btn-sm btn-primary" type="submit">Đối soát</button></div>
            </form>
        @endif
    </div>
</div>

@if($result)
    <div class="card mb-4">
        <div class="card-header fw-semibold">Kết quả hồ sơ #{{ $result['case_id'] }} — khớp {{ $result['matched_count'] }} giao dịch, chênh lệch ròng {{ $vnd((int) $result['difference']) }}</div>
        <div class="card-body row">
            <div class="col-md-6"><h6>Chỉ có trên sao kê</h6>
                @forelse($result['statement_only'] as $line)<div class="small">{{ \App\Support\VnDate::show($line['date']) }} · {{ $vnd((int) $line['amount']) }} · {{ $line['reference'] }}</div>@empty<div class="small text-muted">Không có</div>@endforelse
            </div>
            <div class="col-md-6"><h6>Chỉ có trên sổ</h6>
                @forelse($result['book_only'] as $row)<div class="small">{{ \App\Support\VnDate::show($row['occurred_at']) }} · {{ $row['direction'] === 'in' ? '+' : '-' }}{{ $vnd((int) $row['amount']) }} · {{ $row['description'] }}</div>@empty<div class="small text-muted">Không có</div>@endforelse
            </div>
        </div>
    </div>
@endif

<div class="card">
    <div class="card-header fw-semibold">Hồ sơ đối soát gần đây</div>
    <div class="card-body p-0">
        @if($cases->isEmpty())
            <div class="text-center text-muted py-4"><strong>Chưa có dữ liệu</strong></div>
        @else
            <table class="table table-sm mb-0">
                <thead><tr><th>Hồ sơ</th><th>Tài khoản</th><th>Kỳ</th><th class="text-end">Khớp</th><th class="text-end">Chênh lệch ròng</th><th>Trạng thái</th></tr></thead>
                <tbody>
                @foreach($cases as $case)
                    <tr><td>#{{ $case->id }}</td><td>{{ $case->data['account_name'] ?? '' }}</td><td class="small">{{ \App\Support\VnDate::show($case->data['from'] ?? null, '') }} → {{ \App\Support\VnDate::show($case->data['to'] ?? null, '') }}</td>
                        <td class="text-end">{{ $case->data['matched_count'] ?? 0 }}</td><td class="text-end">{{ $vnd((int) ($case->data['difference'] ?? 0)) }}</td>
                        <td>{{ ['open' => 'Chờ xử lý', 'matched' => 'Khớp', 'resolved' => 'Đã xử lý'][$case->status] ?? $case->status }}</td></tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </div>
</div>
@endsection
