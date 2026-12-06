@extends('layouts.metis')
@section('title', 'Phiếu kho #'.$document->id.' · '.$shop['shop_name'])
@section('topbar', 'Quản lý kho')
@section('content')
@php
    use App\Domains\Operations\Services\C04_Inventory\StockDocumentService;
    use App\Domains\Shared\InventoryService;
    use App\Domains\Shared\MoneyService;

    $statusLabels = ['draft' => 'Nháp', 'posted' => 'Đã ghi sổ', 'reversed' => 'Đã đảo', 'cancelled' => 'Đã hủy'];
    $needsApproval = in_array($document->kind, StockDocumentService::APPROVAL_KINDS, true);
@endphp

<x-page-header :title="StockDocumentService::label($document->kind).' #'.$document->id" :subtitle="$document->reason" />

@include('ops.c04._nav')

<div class="card mb-3">
    <div class="card-body row g-2">
        <div class="col-md-3"><span class="text-muted small d-block">Trạng thái</span><strong>{{ $statusLabels[$document->status] ?? $document->status }}</strong></div>
        <div class="col-md-3"><span class="text-muted small d-block">Kho</span>{{ $document->warehouse_name }}@if($document->target_warehouse_name) → {{ $document->target_warehouse_name }}@endif</div>
        <div class="col-md-3"><span class="text-muted small d-block">Người lập</span>{{ $document->user_name }}</div>
        <div class="col-md-3"><span class="text-muted small d-block">Ghi sổ lúc</span>{{ $document->posted_at ? \Illuminate\Support\Carbon::parse($document->posted_at)->format('d/m/Y H:i') : '—' }}</div>
        @if($document->reverse_reason)
            <div class="col-12"><span class="text-muted small">Lý do đảo / hủy:</span> {{ $document->reverse_reason }}</div>
        @endif
    </div>
</div>

<div class="card mb-3">
    <div class="card-body p-0">
        @if($lines->isEmpty())
            <div class="empty-state"><strong>Chưa có dữ liệu</strong><span>Phiếu chưa có dòng nào.</span></div>
        @else
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>Nguyên liệu</th><th class="text-end">Số lượng</th><th>Lô</th><th>Hạn dùng</th>@if($canCost)<th class="text-end">Giá trị</th>@endif</tr></thead>
                <tbody>
                    @foreach($lines as $line)
                        @php $lots = json_decode((string) ($line->lot_snapshot ?? '[]'), true) ?: []; @endphp
                        <tr>
                            <td>{{ $line->ingredient_name }}</td>
                            <td class="text-end">{{ InventoryService::format((int) $line->quantity_milli) }} {{ $line->unit }}</td>
                            <td>
                                @if($lots !== [])
                                    {{ collect($lots)->map(fn ($lot) => $lot['lot_code'].' ('.InventoryService::format((int) $lot['quantity_milli']).')')->implode(', ') }}
                                @else
                                    {{ $line->lot_code ?? $line->lot_code_current ?? 'Tự chọn theo FEFO' }}
                                @endif
                            </td>
                            <td>{{ $line->expires_on ? \Illuminate\Support\Carbon::parse($line->expires_on)->format('d/m/Y') : '—' }}</td>
                            @if($canCost)<td class="text-end">{{ MoneyService::formatVnd((int) $line->total_cost) }}</td>@endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
</div>

<div class="d-flex flex-wrap gap-2">
    @if($document->status === 'draft' && $canManage && (! $needsApproval || $canApprove))
        <form method="post" action="{{ route('c04.documents.post', $document->id) }}">
            @csrf
            <button class="btn btn-primary">{{ $needsApproval ? 'Phê duyệt & ghi sổ' : 'Ghi sổ' }}</button>
        </form>
    @elseif($document->status === 'draft' && $needsApproval)
        <span class="badge text-bg-warning align-self-center">Chờ quản lý phê duyệt</span>
    @endif
    @if($document->status === 'draft' && $canManage)
        <form method="post" action="{{ route('c04.documents.cancel', $document->id) }}" class="d-flex gap-2">
            @csrf
            <input class="form-control form-control-sm" name="reason" required maxlength="200" placeholder="Lý do hủy nháp">
            <button class="btn btn-outline-secondary btn-sm">Hủy nháp</button>
        </form>
    @endif
    @if($document->status === 'posted' && $canApprove && ($document->kind === 'receipt' || in_array($document->kind, StockDocumentService::OUTBOUND_KINDS, true)))
        <form method="post" action="{{ route('c04.documents.reverse', $document->id) }}" class="d-flex gap-2">
            @csrf
            <input class="form-control form-control-sm" name="reason" required maxlength="150" placeholder="Lý do đảo phiếu">
            <button class="btn btn-outline-danger btn-sm">Đảo phiếu</button>
        </form>
    @endif
</div>
@endsection
