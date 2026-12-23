@extends('layouts.metis')
@section('title', 'Chênh lệch số dư · '.$shop['shop_name'])
@section('topbar', 'Sổ quỹ & dòng tiền')

@section('content')
@php
    $vnd = fn (int $amount): string => \App\Domains\Shared\MoneyService::formatVnd($amount);
    $labels = ['open' => 'Chờ xử lý', 'resolved' => 'Đã xử lý', 'matched' => 'Khớp'];
@endphp

<x-page-header title="Kiểm tra chênh lệch số dư" subtitle="Khoản chưa khớp từ kiểm đếm tiền mặt và đối soát sao kê. Xử lý bằng giải trình hoặc bút toán điều chỉnh có người duyệt; hồ sơ không bị sửa/xóa." />

@include('admin.d09._nav')

<div class="mb-3 d-flex gap-2">
    @foreach($labels as $key => $label)
        <a class="btn btn-sm {{ $status === $key ? 'btn-dark' : 'btn-outline-dark' }}" href="{{ route('d09.discrepancies.index', ['status' => $key]) }}">{{ $label }}</a>
    @endforeach
</div>

<div class="card">
    <div class="card-body p-0">
        @if($cases->isEmpty())
            <div class="text-center text-muted py-5"><i class="bi bi-check2-circle fs-2 d-block mb-2"></i><strong>Chưa có dữ liệu</strong></div>
        @else
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>Hồ sơ</th><th>Loại</th><th>Quỹ</th><th>Chi tiết</th><th class="text-end">Chênh lệch</th><th>Người lập</th><th>Xử lý</th></tr></thead>
                <tbody>
                @foreach($cases as $case)
                    <tr>
                        <td>#{{ $case->id }}<div class="small text-muted">{{ \App\Support\VnDate::show($case->created_at) }}</div></td>
                        <td>{{ ($case->data['type'] ?? '') === 'cash' ? 'Tiền mặt' : 'Chuyển khoản' }}</td>
                        <td>{{ $case->data['account_name'] ?? '' }}</td>
                        <td class="small">
                            @if(($case->data['type'] ?? '') === 'cash')
                                Sổ {{ $vnd((int) $case->data['book_balance']) }} · Đếm {{ $vnd((int) $case->data['counted']) }}
                            @else
                                {{ count($case->data['statement_only'] ?? []) }} dòng sao kê, {{ count($case->data['book_only'] ?? []) }} giao dịch sổ chưa khớp
                            @endif
                            @if($case->resolution)<div class="text-success">{{ $case->resolution['resolution'] === 'adjust' ? 'Đã điều chỉnh' : 'Đã giải trình' }}: {{ $case->resolution['note'] ?? '' }}</div>@endif
                        </td>
                        <td class="text-end fw-semibold">{{ $vnd((int) ($case->data['difference'] ?? 0)) }}</td>
                        <td class="small">{{ $case->user_name }}</td>
                        <td>
                            @if($case->status === 'open')
                                @if($isOwner || (int) $case->user_id !== $actorId)
                                    <form class="d-flex gap-1" method="post" action="{{ route('d09.discrepancies.resolve', $case->id) }}">@csrf
                                        <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                                        <select class="form-select form-select-sm" name="resolution" style="width:9rem">
                                            <option value="explained">Giải trình</option>
                                            @if(($case->data['type'] ?? '') === 'cash')<option value="adjust">Ghi điều chỉnh</option>@endif
                                        </select>
                                        <input class="form-control form-control-sm" name="note" placeholder="Nội dung" required minlength="3">
                                        <button class="btn btn-sm btn-primary" type="submit">Xử lý</button>
                                    </form>
                                @else
                                    <span class="small text-muted">Chờ người khác xử lý</span>
                                @endif
                            @else
                                {{ $labels[$case->status] ?? $case->status }}
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </div>
</div>
@endsection
