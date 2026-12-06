@extends('layouts.metis')
@section('title', 'In mã QR · '.$table->name)
@section('topbar', 'In mã QR · '.$table->name)

@section('content')
<x-page-header title="Thẻ mã QR · {{ $table->name }}" subtitle="{{ ($branch->name ?? $shop['shop_name']) }} · {{ $areaName ?: 'Khu vực chung' }}" :back="['url' => route('b02.tables.show', $table->id), 'label' => 'Chi tiết bàn']">
    <a class="btn btn-outline-secondary" href="{{ route('b02.tables.qr.svg', ['id' => $table->id, 'download' => 1]) }}">
        <i class="bi bi-download me-1"></i> Tải SVG
    </a>
    <button class="btn btn-primary" type="button" onclick="window.print()">
        <i class="bi bi-printer me-1"></i> In thẻ QR
    </button>
</x-page-header>

<div class="card mx-auto" style="max-width: 420px;">
    <div class="card-body text-center p-4">
        <div class="fw-bold fs-5 mb-1">{{ $branch->name ?? $shop['shop_name'] }}</div>
        <div class="text-muted small mb-3">
            {{ $table->name }}@if($table->code) ({{ $table->code }})@endif · {{ $areaName ?: 'Khu vực chung' }}@if(!empty($area?->floor)) · {{ $area->floor }}@endif
        </div>
        <div class="border rounded p-2 bg-white d-inline-block mb-3">
            {!! $svg !!}
        </div>
        <div class="small text-muted text-break">
            Liên kết gọi món: <code>{{ $menuUrl }}</code>
        </div>
    </div>
</div>
@endsection
