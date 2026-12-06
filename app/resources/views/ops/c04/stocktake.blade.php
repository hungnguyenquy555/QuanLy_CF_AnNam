@extends('layouts.metis')
@section('title', $stocktake->code.' · '.$shop['shop_name'])
@section('topbar', 'Quản lý kho')
@section('content')
@php
    use App\Domains\Operations\Services\C04_Inventory\StocktakeService;
    use App\Domains\Shared\InventoryService;
    use App\Domains\Shared\MoneyService;

    $qty = fn (int $milli): string => ($milli < 0 ? '-' : '').InventoryService::format(abs($milli));
    $isCounting = $stocktake->status === 'counting';
@endphp

<x-page-header :title="(StocktakeService::KINDS[$stocktake->kind] ?? $stocktake->kind).' '.$stocktake->code" :subtitle="$stocktake->warehouse_name.' · '.(StocktakeService::STATUSES[$stocktake->status] ?? $stocktake->status)" />

@include('ops.c04._nav')

<div class="card mb-3">
    <div class="card-body row g-2">
        <div class="col-md-4"><span class="text-muted small d-block">Lý do / phạm vi</span>{{ $stocktake->reason ?: '—' }}</div>
        <div class="col-md-3"><span class="text-muted small d-block">Thời điểm chốt số hệ thống</span>{{ \Illuminate\Support\Carbon::parse($stocktake->created_at)->format('d/m/Y H:i') }}</div>
        <div class="col-md-2"><span class="text-muted small d-block">Người lập</span>{{ $stocktake->creator_name }}</div>
        <div class="col-md-3"><span class="text-muted small d-block">Người duyệt</span>{{ $stocktake->approver_name ?? '—' }}</div>
        <div class="col-12 small text-muted">Chênh lệch = số đếm - tồn hệ thống tại thời điểm chốt. Các nhập/xuất phát sinh sau thời điểm chốt được giữ nguyên (bù movement); khi duyệt chỉ ghi phần chênh lệch.</div>
    </div>
</div>

<form method="post" action="{{ route('c04.stocktakes.count', $stocktake->id) }}">
    @csrf
    <div class="card mb-3">
        <div class="card-body p-0">
            @if($lines->isEmpty())
                <div class="empty-state"><strong>Chưa có dữ liệu</strong><span>Phiên chưa có dòng nào.</span></div>
            @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Nguyên liệu</th><th class="text-end">Tồn hệ thống lúc chốt</th><th class="text-end">Phát sinh sau chốt</th>
                                <th class="text-end">Số đếm thực tế</th><th class="text-end">Chênh lệch</th>
                                @if($canCost)<th class="text-end">Giá trị chênh lệch</th>@endif
                                <th>Ghi chú</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($lines as $line)
                                <tr>
                                    <td>{{ $line->ingredient_name }} <small class="text-muted">{{ $line->unit }}</small></td>
                                    <td class="text-end">{{ $qty((int) $line->system_milli) }}</td>
                                    <td class="text-end">{{ $stocktake->status === 'posted' ? '—' : $qty((int) $line->moved_since_milli) }}</td>
                                    <td class="text-end">
                                        @if($isCounting && $canManage)
                                            <input class="form-control form-control-sm text-end" name="counts[{{ $line->ingredient_id }}][counted]" value="{{ InventoryService::milliToDecimal((int) $line->counted_milli) }}" inputmode="decimal" aria-label="Số đếm {{ $line->ingredient_name }}">
                                        @else
                                            {{ $qty((int) $line->counted_milli) }}
                                        @endif
                                    </td>
                                    <td class="text-end {{ $line->delta_milli < 0 ? 'text-danger' : ($line->delta_milli > 0 ? 'text-success' : '') }}">{{ $line->delta_milli > 0 ? '+' : '' }}{{ $qty((int) $line->delta_milli) }}</td>
                                    @if($canCost)<td class="text-end">{{ MoneyService::formatVnd((int) $line->value_delta) }}</td>@endif
                                    <td>
                                        @if($isCounting && $canManage)
                                            <input class="form-control form-control-sm" name="counts[{{ $line->ingredient_id }}][note]" value="{{ $line->note }}" maxlength="255" aria-label="Ghi chú {{ $line->ingredient_name }}">
                                        @else
                                            {{ $line->note }}
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
    @if($isCounting && $canManage && $lines->isNotEmpty())
        <button class="btn btn-outline-primary mb-3">Lưu số đếm</button>
    @endif
</form>

<div class="d-flex flex-wrap gap-2">
    @if($isCounting && $canManage)
        <form method="post" action="{{ route('c04.stocktakes.submit', $stocktake->id) }}">
            @csrf
            <button class="btn btn-primary">Gửi đề nghị điều chỉnh chênh lệch</button>
        </form>
    @endif
    @if($stocktake->status === 'submitted' && $canApprove)
        <form method="post" action="{{ route('c04.stocktakes.approve', $stocktake->id) }}">
            @csrf
            <button class="btn btn-success">Phê duyệt & ghi sổ</button>
        </form>
    @endif
    @if(in_array($stocktake->status, ['counting', 'submitted'], true) && $canApprove)
        <form method="post" action="{{ route('c04.stocktakes.reject', $stocktake->id) }}" class="d-flex gap-2">
            @csrf
            <input class="form-control form-control-sm" name="reason" required maxlength="200" placeholder="Lý do từ chối">
            <button class="btn btn-outline-danger btn-sm">Từ chối</button>
        </form>
    @endif
</div>
@endsection
