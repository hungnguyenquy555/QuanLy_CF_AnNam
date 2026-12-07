@extends('layouts.metis')
@section('title', 'Tra cứu khách hàng · '.$shop['shop_name'])
@section('topbar', 'Tra cứu khách hàng (E01)')

@section('content')
<x-page-header
    title="Tra cứu khách hàng tại quầy"
    subtitle="Nhập chính xác số điện thoại, email đã xác minh hoặc mã khách. Thông tin liên hệ luôn được che bớt."
/>

@include('crm.e01._nav')

<div class="card mb-4">
    <div class="card-body">
        <form method="get" action="{{ route('e01.lookup') }}" class="row g-2">
            <div class="col-md-6"><input class="form-control" name="q" value="{{ $q }}" maxlength="160" placeholder="VD: 0901234567, KH-000012" required></div>
            <div class="col-md-2"><button class="btn btn-primary" type="submit">Tra cứu</button></div>
        </form>
    </div>
</div>

<div class="card">
    @if(! $result)
        <div class="card-body text-center text-muted py-5">
            <strong>Chưa có dữ liệu</strong>
            <div class="small mt-1">{{ ! empty($searched) ? 'Không tìm thấy khách hàng khớp chính xác.' : 'Nhập liên hệ để tra cứu.' }}</div>
        </div>
    @else
        <div class="card-body">
            <dl class="row mb-0">
                <dt class="col-sm-3">Mã khách</dt><dd class="col-sm-9">{{ $result['code'] }}</dd>
                <dt class="col-sm-3">Họ tên</dt><dd class="col-sm-9">{{ $result['name'] }}</dd>
                <dt class="col-sm-3">Số điện thoại</dt><dd class="col-sm-9">{{ $result['phone'] }}</dd>
                <dt class="col-sm-3">Hạng</dt><dd class="col-sm-9">{{ $result['tier_label'] }}</dd>
                <dt class="col-sm-3">Điểm hiện có</dt><dd class="col-sm-9">{{ $result['points'] ?? 0 }}</dd>
                <dt class="col-sm-3">Phân loại</dt><dd class="col-sm-9">{{ implode(', ', $result['class_labels']) ?: '—' }}</dd>
            </dl>
        </div>
    @endif
</div>
@endsection
