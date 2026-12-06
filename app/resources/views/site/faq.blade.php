{{-- Frequently asked questions grouped by category (SRS A09.10). Question is the post title; the answer is the body, or the excerpt when the body is empty. --}}
@extends('layouts.site')
@section('title', 'Câu hỏi thường gặp · '.$shop['shop_name'])
@section('description', 'Giải đáp nhanh về thực đơn, đặt món, đặt bàn, thanh toán và tài khoản tại '.$shop['shop_name'].'.')
@section('content')
<div class="s-page-head"><div class="s-wrap"><h1>Câu hỏi thường gặp</h1><p>Giải đáp nhanh về thực đơn, đặt món, đặt bàn, thanh toán và tài khoản.</p></div></div>
<section class="s-section">
    <div class="s-wrap">
        <div class="s-article">
            @if($faqs->isNotEmpty())
                @if($faqs->count() > 1)
                    <nav class="s-chips" aria-label="Chủ đề câu hỏi" style="justify-content:flex-start;margin-bottom:28px">
                        @foreach($faqs->keys() as $group)<a class="s-chip" href="#chu-de-{{ $loop->iteration }}">{{ $group }}</a>@endforeach
                    </nav>
                @endif
                @foreach($faqs as $group => $items)
                    <section class="s-faq" id="chu-de-{{ $loop->iteration }}" style="margin-bottom:28px">
                        <h2 style="font-size:1.35rem">{{ $group }}</h2>
                        @foreach($items as $faq)
                            @php $answer = trim((string) ($faq->body ?: $faq->excerpt)); @endphp
                            <details id="cau-hoi-{{ $faq->id }}">
                                <summary>{{ $faq->title }}</summary>
                                <div class="s-prose" style="margin-top:8px">{{ $answer !== '' ? $answer : 'Quán đang cập nhật câu trả lời. Bạn có thể hỏi trực tiếp qua trang liên hệ.' }}</div>
                            </details>
                        @endforeach
                    </section>
                @endforeach
            @else
                <p class="s-empty">Quán đang soạn phần hỏi đáp. Bạn cứ gửi câu hỏi, quán sẽ trả lời sớm nhất có thể.</p>
            @endif

            <div class="s-panel" style="text-align:center;margin-top:32px">
                <h2 style="margin-top:0;font-size:1.3rem">Chưa tìm thấy câu trả lời?</h2>
                <p>Gửi câu hỏi qua trang liên hệ, quán sẽ trả lời qua email hoặc điện thoại bạn để lại.</p>
                @if($shop['shop_phone'])<p>Cần gấp? Gọi <a href="{{ \App\Support\Website::telHref($shop['shop_phone']) }}">{{ $shop['shop_phone'] }}</a>.</p>@endif
                <a class="s-btn" href="{{ route('site.contact') }}">Gửi câu hỏi cho quán</a>
            </div>
        </div>
    </div>
</section>
@push('scripts')
<script>
(function () {
    // Open the question a link points to, e.g. /hoi-dap#cau-hoi-12.
    function openFromHash() {
        var target = location.hash ? document.getElementById(decodeURIComponent(location.hash.slice(1))) : null;
        if (target && target.tagName === 'DETAILS') { target.open = true; }
    }
    window.addEventListener('hashchange', openFromHash);
    openFromHash();
})();
</script>
@endpush
@endsection
