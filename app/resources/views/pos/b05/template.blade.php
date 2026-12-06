@extends('layouts.metis')
@section('title', 'Mẫu phiếu tính tiền · '.$shop['shop_name'])
@section('topbar', 'Mẫu phiếu tính tiền (B05)')

@section('content')
<x-page-header title="Mẫu phiếu tính tiền" subtitle="Thay đổi chỉ áp dụng cho phiếu phát hành sau này; phiếu đã phát hành giữ nguyên." :back="['url' => route('b05.index'), 'label' => 'Danh sách']">
</x-page-header>

@if(session('status'))<div class="alert alert-success">{{ session('status') }}</div>@endif
@if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif

<div class="row g-3">
    <div class="col-lg-7">
        <form method="post" action="{{ route('b05.template.save') }}" enctype="multipart/form-data" class="card card-body row g-2">
            @csrf
            <div class="col-md-6"><label class="form-label small" for="t-legal">Tên pháp lý</label><input class="form-control form-control-sm" id="t-legal" name="legal_name" maxlength="150" value="{{ old('legal_name', $tpl['legal_name']) }}"></div>
            <div class="col-md-6"><label class="form-label small" for="t-tax">Mã số thuế</label><input class="form-control form-control-sm" id="t-tax" name="tax_code" maxlength="14" value="{{ old('tax_code', $tpl['tax_code']) }}"></div>
            <div class="col-12 small text-muted">Tên, địa chỉ, điện thoại quán lấy từ Cấu hình hệ thống: {{ $tpl['shop_name'] }}@if($tpl['shop_address']) · {{ $tpl['shop_address'] }}@endif @if($tpl['shop_phone']) · {{ $tpl['shop_phone'] }}@endif</div>
            <div class="col-12"><label class="form-label small" for="t-footer">Lời cảm ơn cuối phiếu</label><input class="form-control form-control-sm" id="t-footer" name="footer" maxlength="300" value="{{ old('footer', $tpl['footer']) }}"></div>
            <div class="col-12"><label class="form-label small" for="t-policy">Chính sách</label><textarea class="form-control form-control-sm" id="t-policy" name="policy" maxlength="500" rows="2">{{ old('policy', $tpl['policy']) }}</textarea></div>
            <div class="col-12"><label class="form-label small" for="t-qr">Liên kết QR (https)</label><input class="form-control form-control-sm" id="t-qr" name="qr_url" maxlength="255" value="{{ old('qr_url', $tpl['qr_url']) }}"></div>
            <div class="col-md-4"><label class="form-label small" for="t-paper">Khổ giấy</label><select class="form-select form-select-sm" id="t-paper" name="paper_mm"><option value="80" @selected($tpl['paper_mm'] === 80)>80mm</option><option value="58" @selected($tpl['paper_mm'] === 58)>58mm</option></select></div>
            <div class="col-md-8"><label class="form-label small" for="t-logo">Logo (PNG/JPG, tối đa 200KB, nên đơn sắc)</label><input type="file" class="form-control form-control-sm" id="t-logo" name="logo" accept="image/png,image/jpeg"></div>
            <div class="col-12 d-flex flex-wrap gap-3">
                <label class="form-check-label small"><input class="form-check-input" type="checkbox" name="show_logo" value="1" @checked($tpl['show_logo'] === '1')> Hiện logo</label>
                <label class="form-check-label small"><input class="form-check-input" type="checkbox" name="show_table" value="1" @checked($tpl['show_table'] === '1')> Hiện bàn / kênh</label>
                <label class="form-check-label small"><input class="form-check-input" type="checkbox" name="show_payment_detail" value="1" @checked($tpl['show_payment_detail'] === '1')> Hiện chi tiết thanh toán</label>
                @if($tpl['logo_url'])<label class="form-check-label small"><input class="form-check-input" type="checkbox" name="remove_logo" value="1"> Gỡ logo hiện tại</label>@endif
            </div>
            <div class="col-12"><button class="btn btn-sm btn-primary" type="submit">Lưu mẫu</button></div>
        </form>
    </div>
    <div class="col-lg-5">
        <div class="card"><div class="card-header">Xem trước đầu/cuối phiếu</div><div class="card-body text-center small">
            @if($tpl['show_logo'] === '1' && $tpl['logo_url'])<img src="{{ $tpl['logo_url'] }}" alt="Logo" style="max-height:60px"><br>@endif
            <strong>{{ mb_strtoupper($tpl['legal_name'] ?: $tpl['shop_name']) }}</strong><br>
            @if($tpl['shop_address']){{ $tpl['shop_address'] }}<br>@endif
            @if($tpl['tax_code'])MST: {{ $tpl['tax_code'] }}<br>@endif
            <hr>
            {{ $tpl['footer'] }}<br>@if($tpl['policy']){{ $tpl['policy'] }}<br>@endif @if($tpl['qr_url']){{ $tpl['qr_url'] }}@endif
        </div></div>
    </div>
</div>
@endsection