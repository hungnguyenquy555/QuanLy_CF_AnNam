@extends('layouts.metis')
@section('title', 'Mã QR thành viên · '.$shop['shop_name'])
@section('topbar', 'Thành viên & tích điểm (E02)')

@section('content')
<x-page-header
    title="Thẻ thành viên điện tử"
    subtitle="Mã QR chỉ chứa token mã hóa có hạn dùng, không chứa tên, số điện thoại hay email."
    :back="['url' => route('e02.members.show', $card['customer_id']), 'label' => 'Về lịch sử điểm']"
/>

<div class="card mx-auto" style="max-width: 22rem">
    <div class="card-body text-center">
        <div class="small text-muted">Mã thành viên</div>
        <div class="h4 mb-1"><code>{{ $card['member_code'] }}</code></div>
        <div class="mb-2">Hạng <strong>{{ $card['tier_name'] }}</strong> · {{ $card['status_label'] }}</div>
        <img src="{{ $qr['svg_data_uri'] }}" alt="Mã QR thành viên {{ $card['member_code'] }}" class="img-fluid" style="max-width: 16rem">
        <div class="small text-muted mt-2">Hết hạn lúc {{ \Illuminate\Support\Carbon::parse($qr['expires_at'])->timezone(config('app.timezone'))->format('H:i d/m/Y') }}</div>
    </div>
</div>
@endsection
