{{-- Sticky guest header. Needs $table (name, area, qr_token); optional $back URL shows a back button instead of the logo link. --}}
<header class="g-header">
    <div class="g-header-inner">
        @isset($back)
            <a class="g-back" href="{{ $back }}" aria-label="Quay lại menu">@include('guest.partials.icon', ['name' => 'back'])</a>
        @endisset
        <a class="g-brand" href="{{ route('qr.menu', $table->qr_token) }}">
            @empty($back)<img src="{{ \App\Support\Brand::logoUrl() }}" alt="" width="38" height="38">@endempty
            <span class="g-brand-text">
                <strong>{{ $shop['shop_name'] }}</strong>
                <span class="g-table-chip"><b>{{ $table->name }}</b>@if($table->area) · {{ $table->area }}@endif</span>
            </span>
        </a>
        <div class="g-header-actions">
            <form method="post" action="{{ route('qr.request', $table->qr_token) }}">@csrf<input type="hidden" name="type" value="call_staff"><button class="g-icon-btn" type="submit" aria-label="Gọi nhân viên" title="Gọi nhân viên">@include('guest.partials.icon', ['name' => 'bell'])Nhân viên</button></form>
            <form method="post" action="{{ route('qr.request', $table->qr_token) }}">@csrf<input type="hidden" name="type" value="request_bill"><button class="g-icon-btn" type="submit" aria-label="Yêu cầu thanh toán" title="Yêu cầu thanh toán">@include('guest.partials.icon', ['name' => 'receipt'])Thanh toán</button></form>
        </div>
    </div>
</header>
