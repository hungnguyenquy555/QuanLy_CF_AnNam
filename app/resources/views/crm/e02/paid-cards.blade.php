@extends('layouts.metis')
@section('title', 'Thẻ thành viên · '.$shop['shop_name'])
@section('topbar', 'Thành viên & tích điểm')

@section('content')
@php($money = fn ($v) => number_format((int) $v, 0, ',', '.').' ₫')
<x-page-header
    :title="'Thẻ thành viên '.$shop['shop_name']"
    subtitle="Thẻ {{ $money($terms['price']) }} · hiệu lực {{ $terms['days'] }} ngày · mỗi ngày giảm {{ $money($terms['daily_discount']) }} cho một hóa đơn."
/>
@include('crm.e02._nav')

<div class="row g-3">
    <div class="col-lg-4">
        <div class="card">
            <div class="card-header"><i class="bi bi-person-badge me-2"></i>Bán thẻ tại quầy</div>
            <form method="post" action="{{ route('e02.paid-cards.sell') }}" class="card-body vstack gap-3">@csrf
                <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <div>
                    <label class="form-label" for="card-phone">Số điện thoại khách</label>
                    <input class="form-control" id="card-phone" name="phone" inputmode="tel" maxlength="20" value="{{ old('phone') }}" required>
                    <div class="form-text">Khách đã có hồ sơ thì thẻ gắn vào hồ sơ đó.</div>
                </div>
                <div>
                    <label class="form-label" for="card-name">Tên khách</label>
                    <input class="form-control" id="card-name" name="name" maxlength="80" value="{{ old('name') }}">
                    <div class="form-text">Bắt buộc khi khách chưa có hồ sơ.</div>
                </div>
                <div>
                    <label class="form-label" for="card-email">Email (không bắt buộc)</label>
                    <input class="form-control" id="card-email" name="email" type="email" maxlength="160" value="{{ old('email') }}">
                </div>
                <div>
                    <span class="form-label d-block">Khách trả bằng</span>
                    <div class="btn-group w-100" role="group">
                        <input type="radio" class="btn-check" name="method" id="card-cash" value="cash" checked>
                        <label class="btn btn-outline-primary" for="card-cash"><i class="bi bi-cash me-1"></i>Tiền mặt</label>
                        <input type="radio" class="btn-check" name="method" id="card-transfer" value="transfer">
                        <label class="btn btn-outline-primary" for="card-transfer"><i class="bi bi-bank me-1"></i>Chuyển khoản</label>
                    </div>
                    <div class="form-text">Tiền mặt cần ca đang mở; tiền vào két của ca.</div>
                </div>
                <button class="btn btn-primary"><i class="bi bi-plus-circle me-1"></i>Bán thẻ · {{ $money($terms['price']) }}</button>
            </form>
        </div>
    </div>
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header"><i class="bi bi-list-ul me-2"></i>Thẻ đã bán</div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Mã thẻ</th><th>Khách</th><th>Hiệu lực</th><th class="text-end">Đã dùng</th><th class="text-end">Đã giảm</th><th>Trạng thái</th></tr></thead>
                    <tbody>
                    @forelse($cards as $card)
                        @php($expired = $card->expires_on < now()->toDateString())
                        <tr>
                            <td><code>{{ $card->code }}</code></td>
                            <td>{{ $card->customer_name }}<div class="small text-muted">{{ \App\Domains\Crm\Services\E01_Crm\CustomerContact::maskPhone($card->customer_phone) }}</div></td>
                            <td class="small">{{ date('d/m/Y', strtotime($card->starts_on)) }} → {{ date('d/m/Y', strtotime($card->expires_on)) }}</td>
                            <td class="text-end">{{ (int) $card->uses }} lần</td>
                            <td class="text-end">{{ $money($card->saved) }}</td>
                            <td>
                                @if($card->status !== 'active')<span class="badge bg-secondary">Đã hủy</span>
                                @elseif($expired)<span class="badge bg-warning-subtle text-warning-emphasis">Hết hạn</span>
                                @else<span class="badge bg-success-subtle text-success-emphasis">Còn hạn</span>@endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-center text-muted py-4">Chưa bán thẻ nào.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection
