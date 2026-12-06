{{-- Privacy, terms of use and payment/refund policies (SRS A09.11–A09.13). Text comes from shop settings, or the built-in default when empty. --}}
@extends('layouts.site')
@php
    $updatedOn = null;
    if (($shop['policies_updated_on'] ?? '') !== '') {
        try {
            $updatedOn = \Carbon\Carbon::parse($shop['policies_updated_on']);
        } catch (\Throwable $e) {
            $updatedOn = null;
        }
    }
    $body = trim($text);
@endphp
@section('title', $title.' · '.$shop['shop_name'])
@section('description', $body !== '' ? \Illuminate\Support\Str::limit(\Illuminate\Support\Str::squish($body), 155) : $title)
@section('content')
<div class="s-page-head"><div class="s-wrap"><h1>{{ $title }}</h1>@if($updatedOn)<p>Cập nhật ngày <time datetime="{{ $updatedOn->toDateString() }}">{{ $updatedOn->format('d/m/Y') }}</time></p>@endif</div></div>
<section class="s-section">
    <div class="s-wrap">
        <div class="s-article">
            <nav class="s-tabs" aria-label="Các chính sách của quán">
                @foreach(\App\Support\Website::POLICIES as $slug => $policy)
                    <a class="s-chip {{ $slug === $page ? 'active' : '' }}" href="{{ route('site.policy', $slug) }}" @if($slug === $page) aria-current="page" @endif>{{ $policy['title'] }}</a>
                @endforeach
            </nav>
            <article class="s-panel">
                @if($body !== '')<div class="s-prose">{{ $body }}</div>@else<p>Quán đang cập nhật nội dung này.</p>@endif
            </article>
            <p class="s-post-meta" style="margin-top:18px">Có thắc mắc về chính sách? Xem <a href="{{ route('site.faq') }}">câu hỏi thường gặp</a> hoặc <a href="{{ route('site.contact') }}">liên hệ với quán</a>.</p>
        </div>
    </div>
</section>
@endsection
