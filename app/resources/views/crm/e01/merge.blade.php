@extends('layouts.metis')
@section('title', 'Xem trước hợp nhất · '.$shop['shop_name'])
@section('topbar', 'Hợp nhất hồ sơ khách (E01)')

@section('content')
<x-page-header
    title="Xem trước hợp nhất hồ sơ"
    subtitle="Mọi đơn hàng, điểm, địa chỉ, đặt bàn, ghi chú của hồ sơ phụ chuyển sang hồ sơ chính. Hồ sơ phụ được đánh dấu đã hợp nhất, giữ nguyên mã, không bị xóa."
/>

@include('crm.e01._nav')

@php($p = $preview['primary'])
@php($s = $preview['secondary'])
<div class="row g-3 mb-3">
    <div class="col-md-6"><div class="card h-100 border-success"><div class="card-body">
        <div class="small text-muted">Hồ sơ chính (giữ lại)</div>
        <div class="h6 mb-1">{{ $p->code }} · {{ $p->name }}</div>
        <div class="small">{{ $fullContact ? $p->phone : \App\Domains\Crm\Services\E01_Crm\CustomerContact::maskPhone($p->phone) }} · {{ $fullContact ? $p->email : \App\Domains\Crm\Services\E01_Crm\CustomerContact::maskEmail($p->email) }}</div>
    </div></div></div>
    <div class="col-md-6"><div class="card h-100"><div class="card-body">
        <div class="small text-muted">Hồ sơ phụ (gộp vào)</div>
        <div class="h6 mb-1">{{ $s->code }} · {{ $s->name }}</div>
        <div class="small">{{ $fullContact ? $s->phone : \App\Domains\Crm\Services\E01_Crm\CustomerContact::maskPhone($s->phone) }} · {{ $fullContact ? $s->email : \App\Domains\Crm\Services\E01_Crm\CustomerContact::maskEmail($s->email) }}</div>
    </div></div></div>
</div>

<div class="card mb-3">
    <div class="card-header"><h2 class="h6 mb-0">Dữ liệu sẽ chuyển sang hồ sơ chính</h2></div>
    @if(empty($preview['moves']))
        <div class="card-body text-center text-muted"><strong>Chưa có dữ liệu</strong><div class="small">Hồ sơ phụ chưa có giao dịch nào.</div></div>
    @else
        <ul class="list-group list-group-flush">
            @foreach($preview['moves'] as $move)<li class="list-group-item d-flex justify-content-between"><span>{{ $move['label'] }}</span><strong>{{ $move['count'] }}</strong></li>@endforeach
        </ul>
    @endif
    <div class="card-footer small">
        Điểm: {{ $preview['points']['primary'] }} + {{ $preview['points']['secondary'] }} = <strong>{{ $preview['points']['after'] }}</strong> điểm.
        @if(! empty($preview['fills'])) Bổ sung vào hồ sơ chính: {{ implode(', ', $preview['fills']) }}.@endif
        Đồng ý quảng cáo giữ theo hồ sơ chính.
    </div>
</div>

<div class="card">
    <div class="card-body">
        <form method="post" action="{{ route('e01.merge') }}" class="row g-2">
            @csrf
            <input type="hidden" name="primary_id" value="{{ $p->id }}">
            <input type="hidden" name="secondary_id" value="{{ $s->id }}">
            <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
            <div class="col-md-9"><input class="form-control" name="reason" maxlength="255" required placeholder="Lý do hợp nhất (VD: khách tạo 2 tài khoản cùng SĐT)"></div>
            <div class="col-md-3"><button class="btn btn-danger w-100" type="submit">Xác nhận hợp nhất</button></div>
        </form>
    </div>
</div>
@endsection
