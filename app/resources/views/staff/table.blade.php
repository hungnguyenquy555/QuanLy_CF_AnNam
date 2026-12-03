@extends('layouts.metis')
@section('title', $table->name.' · '.$shop['shop_name'])
@section('topbar', 'Chi tiết bàn')
@section('content')
@php $canCollect = in_array(auth()->user()->role, ['owner', 'cashier'], true); @endphp
<nav aria-label="breadcrumb">
    <ol class="breadcrumb mb-3">
        <li class="breadcrumb-item"><a href="{{ route('staff.dashboard') }}">Vận hành</a></li>
        <li class="breadcrumb-item active" aria-current="page">{{ $table->name }}</li>
    </ol>
</nav>
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3 mb-4">
    <div>
        <small class="text-muted text-uppercase fw-semibold">{{ $table->area ?: 'Khu vực chung' }}@if($table->capacity) · {{ $table->capacity }} chỗ@endif</small>
        <h1 class="h3 mb-0">{{ $table->name }}</h1>
        <p class="text-muted mb-0">Theo dõi món, trạng thái phục vụ và thanh toán của bàn.</p>
    </div>
    <div class="d-flex flex-wrap align-items-center gap-2">
        <span class="badge fs-6 {{ $session ? 'bg-warning-subtle text-warning-emphasis' : 'bg-success-subtle text-success-emphasis' }}">{{ $session ? 'Đang phục vụ' : 'Bàn trống' }}</span>
        @if($canCollect && $session && $moveTargets->isNotEmpty())
            <button class="btn btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#move-table" aria-expanded="false" aria-controls="move-table"><i class="bi bi-arrow-left-right me-1"></i> Chuyển / gộp bàn</button>
        @endif
        @if($canCollect && $table->active)
            <a class="btn btn-primary" href="{{ route('staff.counter-order', $table->id) }}"><i class="bi bi-plus-lg me-1"></i> Gọi món tại quầy</a>
        @endif
    </div>
</div>

@foreach($guestRequests as $guestRequest)
    <div class="alert {{ $guestRequest->type === 'request_bill' ? 'alert-info' : 'alert-warning' }} d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span><i class="bi {{ $guestRequest->type === 'request_bill' ? 'bi-receipt' : 'bi-bell' }} me-1"></i><strong>{{ \App\Http\Controllers\TableController::REQUEST_LABELS[$guestRequest->type] }}</strong> · {{ \Carbon\Carbon::parse($guestRequest->created_at)->diffForHumans() }}</span>
        @if($canCollect)<form method="post" action="{{ route('staff.requests.done', $guestRequest->id) }}">@csrf <button class="btn btn-sm btn-outline-dark">Đã xử lý</button></form>@endif
    </div>
@endforeach

@if($canCollect && $session && $moveTargets->isNotEmpty())
<div class="collapse mb-4" id="move-table">
    <div class="card card-body">
        <form method="post" action="{{ route('staff.tables.move', $table->id) }}" class="row g-2 align-items-end" onsubmit="return confirm('Chuyển hoặc gộp bàn? Nếu bàn đích đang có khách, toàn bộ món và tiền đã thu sẽ được gộp vào bàn đó.')">@csrf
            <div class="col-md-8">
                <label class="form-label" for="target_table_id">Chuyển khách sang / gộp vào bàn</label>
                <select class="form-select" id="target_table_id" name="target_table_id" required>
                    <option value="">Chọn bàn…</option>
                    <optgroup label="Bàn trống (chuyển sang)">
                        @foreach($moveTargets->whereNull('session_id') as $target)<option value="{{ $target->id }}">{{ $target->name }}</option>@endforeach
                    </optgroup>
                    <optgroup label="Bàn đang phục vụ (gộp vào)">
                        @foreach($moveTargets->whereNotNull('session_id') as $target)<option value="{{ $target->id }}">{{ $target->name }}</option>@endforeach
                    </optgroup>
                </select>
            </div>
            <div class="col-md-4 d-grid"><button class="btn btn-primary"><i class="bi bi-arrow-left-right me-1"></i> Thực hiện</button></div>
        </form>
        <div class="form-text">Chuyển: cả phiên của bàn này sang bàn trống. Gộp: các lượt gọi và thanh toán được dồn vào bàn đích thành một hóa đơn.</div>
    </div>
</div>
@endif

@if(! $session || ! $order)
    <div class="empty-state"><i class="bi bi-grid-3x3-gap"></i><strong>Bàn đang trống</strong><span>Khách có thể quét QR để gọi món, hoặc nhân viên bấm “Gọi món tại quầy”.</span></div>
@else
    @include('staff.partials.order-panel', ['order' => $order, 'context' => $context, 'shift' => $shift, 'table' => $table])
@endif
@endsection
