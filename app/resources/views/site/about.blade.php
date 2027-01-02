@extends('layouts.site')
@section('title', 'Giới thiệu · '.$shop['shop_name'])
@php
    use App\Support\Website;

    [$shortName] = \App\Support\Brand::nameParts();
    // The story's first paragraph stands beside the photo; the others follow under the words the shop put in “…”.
    $story = Website::paragraphs($shop['about_story']);
    $lead = array_shift($story);
    $quote = Website::quoted(implode("\n", $story));
    [$titleStart, $titleEnd] = Website::twoLines($shop['site_tagline'] ?: 'Về '.$shop['shop_name']);

    $photo = $photos['about']->first() ?? $photos['space']->first();
    $photos['space'] = $photos['space']->reject(fn (object $item): bool => $item->id === $photo?->id);
    $address = trim((string) $shop['shop_address']);
    $place = implode(' · ', array_slice(array_map('trim', explode(',', $address)), -2));

    $rows = array_filter([
        'Lịch sử hình thành' => $shop['about_history'],
        'Nguồn gốc nguyên liệu' => $shop['about_ingredients'],
        'Không gian quán' => $shop['about_space'],
        'Đội ngũ' => $shop['about_team'],
    ]);

    // The closing card: a short first line without a full stop is its heading, and the last paragraph says goodbye.
    $style = Website::paragraphs($shop['about_style']);
    $styleTitle = count($style) > 1 && mb_strlen($style[0]) <= 60 && ! preg_match('/[.!?…:;,]$/u', $style[0]) ? array_shift($style) : null;
    $goodbye = count($style) > 1 ? array_pop($style) : null;
@endphp
@section('content')
<section class="s-about">
    <div class="s-wrap">
        <div class="s-about-top {{ $photo ? '' : 'alone' }}">
            <div>
                <p class="s-about-kicker">Câu chuyện {{ $shortName }}</p>
                <h1>{{ $titleStart }}@if($titleEnd) <em>{{ $titleEnd }}</em>@endif</h1>
                @if($lead)<p class="s-prose">{{ $lead }}</p>@elseif(! $rows && ! $style)<p class="s-empty">Quán đang cập nhật phần giới thiệu.</p>@endif
            </div>
            @if($photo)
            <figure class="s-framed">
                <img src="{{ asset($photo->path) }}" alt="{{ $photo->caption ?: 'Ảnh của quán' }}" onerror="this.closest('figure').hidden = true">
                <figcaption><span>@if($place)<svg class="s-line-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M19 10c0 5-7 11-7 11S5 15 5 10a7 7 0 0 1 14 0Z"/><circle cx="12" cy="10" r="2.5"/></svg>{{ $place }}@endif</span>@if($photo->caption)<span>{{ $photo->caption }}</span>@endif</figcaption>
            </figure>
            @endif
        </div>
        @if($story)
        <div class="s-about-row">
            @if($quote)<p class="s-about-quote" aria-hidden="true">“{{ $quote }}”</p>@else<h2>Câu chuyện của quán</h2>@endif
            <div>@foreach($story as $paragraph)<p class="s-prose">{{ $paragraph }}</p>@endforeach</div>
        </div>
        @endif
        @foreach($rows as $heading => $text)
        <div class="s-about-row">
            <h2>{{ $heading }}</h2>
            <div>@foreach(Website::paragraphs($text) as $paragraph)<p class="s-prose">{{ $paragraph }}</p>@endforeach</div>
        </div>
        @endforeach
        @foreach(['space' => 'Không gian quán', 'gallery' => 'Thư viện ảnh'] as $group => $heading)
        @if($photos[$group]->isNotEmpty())
        <div class="s-about-photos">
            <h2>{{ $heading }}</h2>
            <div class="s-gallery">
                @foreach($photos[$group] as $item)
                    <figure><a href="{{ asset($item->path) }}" target="_blank" rel="noopener" title="Xem ảnh lớn"><img src="{{ asset($item->path) }}" alt="{{ $item->caption ?: $heading }}" loading="lazy" onerror="this.closest('figure').hidden = true"></a>@if($item->caption)<figcaption>{{ $item->caption }}</figcaption>@endif</figure>
                @endforeach
            </div>
        </div>
        @endif
        @endforeach
        <div class="s-meet">
            <p class="s-kicker">Hẹn gặp bạn ở {{ $shortName }}</p>
            <h2>{{ $styleTitle ?? ($style ? 'Phong cách của quán' : 'Mời bạn ghé quán') }}</h2>
            @foreach($style as $paragraph)<p class="s-prose">{{ $paragraph }}</p>@endforeach
            <div class="s-meet-place">
                <p><svg class="s-line-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M19 10c0 5-7 11-7 11S5 15 5 10a7 7 0 0 1 14 0Z"/><circle cx="12" cy="10" r="2.5"/></svg><strong>{{ $shop['shop_name'] }}@if($address) — {{ $address }}@endif</strong></p>
                <p><svg class="s-line-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/></svg><span>{{ $shop['opening_hours'] ?: $shop['open_time'].' – '.$shop['close_time'].' hằng ngày' }}@if($shop['closed_note']) · {{ $shop['closed_note'] }}@endif @if($shop['shop_phone']) · <a href="{{ Website::telHref($shop['shop_phone']) }}">{{ $shop['shop_phone'] }}</a>@endif</span></p>
                @if($goodbye)<p>{{ $goodbye }}</p>@endif
                <div class="s-actions">
                    <a class="s-btn" href="{{ route('site.contact') }}">Ghé {{ $shortName }} <svg class="s-line-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12h17m-6-6 6 6-6 6"/></svg></a>
                    @if(Website::safeUrl($shop['map_url']))<a class="s-btn ghost" href="{{ $shop['map_url'] }}" target="_blank" rel="noopener">Chỉ đường</a>@endif
                </div>
            </div>
        </div>
    </div>
</section>
@endsection
