@extends('layouts.metis')
@section('title', ($post ? 'Sửa bài viết' : 'Bài viết mới').' · Website · '.$shop['shop_name'])
@section('topbar', 'Website')
@section('content')
@php
    $typeValue = (string) old('type', $post->type ?? 'news');
    $publishValue = (string) old('publish', $post ? ($post->published_at ? '1' : '0') : '1');
    $eventStartsAt = old('event_starts_at', $post && $post->event_starts_at ? \Carbon\Carbon::parse($post->event_starts_at)->format('Y-m-d\TH:i') : '');
    $expiresOn = old('expires_on', $post && $post->expires_on ? \Carbon\Carbon::parse($post->expires_on)->format('Y-m-d') : '');
    $backUrl = route('admin.website').'#bai-viet';
    $isLive = $post && $post->published_at && $post->type !== 'faq';
    $hasImage = $post && $post->image_path;
@endphp
<x-page-header :title="$post ? 'Sửa bài viết' : 'Bài viết mới'" :subtitle="$post ? $post->title : 'Tin tức, sự kiện, khuyến mãi hoặc câu hỏi thường gặp hiện trên website.'" :back="['url' => $backUrl, 'label' => 'Website']">
    @if($post)
        <x-slot:meta><span class="badge {{ $post->published_at ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' }}">{{ $post->published_at ? 'Đã đăng' : 'Bản nháp' }}</span></x-slot:meta>
    @endif
    @if($isLive)
        <a class="btn btn-outline-secondary" href="{{ route('site.post', $post->slug) }}" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right me-1"></i> Xem trên website</a>
    @elseif($post && $post->published_at)
        <a class="btn btn-outline-secondary" href="{{ route('site.faq') }}" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right me-1"></i> Xem trang Hỏi đáp</a>
    @endif
</x-page-header>

<form method="post" action="{{ $post ? route('admin.website.posts.update', $post->id) : route('admin.website.posts.store') }}" enctype="multipart/form-data">@csrf
<div class="row g-4">
    <div class="col-xl-8">
        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-pencil-square me-2"></i>Nội dung bài</h2></div>
            <div class="card-body">
                <div class="row g-3 mb-3">
                    <div class="col-sm-5">
                        <label class="form-label" for="post-type">Loại bài</label>
                        <select class="form-select @error('type') is-invalid @enderror" id="post-type" name="type" required>
                            @foreach($postTypes as $typeKey => $typeLabel)<option value="{{ $typeKey }}" @selected($typeValue === $typeKey)>{{ $typeLabel }}</option>@endforeach
                        </select>
                        @error('type')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-sm-7">
                        <label class="form-label" for="post-category">Chuyên mục</label>
                        <input class="form-control @error('category') is-invalid @enderror" id="post-category" name="category" maxlength="80" value="{{ old('category', $post->category ?? '') }}" placeholder="Ví dụ: Đặt món, Thanh toán, Thực đơn mới">
                        @error('category')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <div class="form-text">Không bắt buộc. Câu hỏi thường gặp được xếp nhóm theo chuyên mục.</div>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="post-title" data-faq-label="Câu hỏi" data-post-label="Tiêu đề">{{ $typeValue === 'faq' ? 'Câu hỏi' : 'Tiêu đề' }}</label>
                    <input class="form-control @error('title') is-invalid @enderror" id="post-title" name="title" maxlength="160" value="{{ old('title', $post->title ?? '') }}" required>
                    @error('title')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    @if($post && $post->type !== 'faq')<div class="form-text">Đường dẫn trên website: /tin-tuc/{{ $post->slug }} (không đổi khi sửa tiêu đề, để link đã chia sẻ vẫn mở được).</div>@endif
                </div>
                <div class="mb-3" data-post-only @if($typeValue === 'faq') hidden @endif>
                    <label class="form-label" for="post-excerpt">Tóm tắt</label>
                    <textarea class="form-control @error('excerpt') is-invalid @enderror" id="post-excerpt" name="excerpt" maxlength="300" rows="2">{{ old('excerpt', $post->excerpt ?? '') }}</textarea>
                    @error('excerpt')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Một hai câu hiện ở danh sách bài và trang chủ. Với khuyến mãi, ghi rõ điều kiện áp dụng.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="post-body" data-faq-label="Câu trả lời" data-post-label="Nội dung">{{ $typeValue === 'faq' ? 'Câu trả lời' : 'Nội dung' }}</label>
                    <textarea class="form-control @error('body') is-invalid @enderror" id="post-body" name="body" maxlength="20000" rows="12">{{ old('body', $post->body ?? '') }}</textarea>
                    @error('body')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Xuống dòng để tách đoạn. Website hiện chữ thuần, không hiểu mã HTML.</div>
                </div>
                <div data-post-only @if($typeValue === 'faq') hidden @endif>
                    <label class="form-label" for="post-author">Người viết</label>
                    <input class="form-control @error('author_name') is-invalid @enderror" id="post-author" name="author_name" maxlength="80" value="{{ old('author_name', $post->author_name ?? '') }}" placeholder="Ví dụ: {{ $shop['shop_name'] }}">
                    @error('author_name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Không bắt buộc. Tên này hiện công khai cạnh ngày đăng bài.</div>
                </div>
            </div>
        </div>
    </div>

    <div class="col-xl-4">
        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-send me-2"></i>Đăng bài</h2></div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="post-publish">Trạng thái</label>
                    <select class="form-select @error('publish') is-invalid @enderror" id="post-publish" name="publish">
                        <option value="1" @selected($publishValue === '1')>Đăng lên website</option>
                        <option value="0" @selected($publishValue === '0')>Lưu bản nháp (khách không thấy)</option>
                    </select>
                    @error('publish')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    @if($post && $post->published_at)<div class="form-text">Đăng lúc {{ \Carbon\Carbon::parse($post->published_at)->format('H:i d/m/Y') }}.</div>@endif
                </div>
                <div class="mb-3">
                    <label class="form-label" for="post-expires">Ngày hết hạn</label>
                    <input class="form-control @error('expires_on') is-invalid @enderror" id="post-expires" name="expires_on" type="date" value="{{ $expiresOn }}">
                    @error('expires_on')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Không bắt buộc. Sau ngày này bài không còn hiện ở trang chủ; hợp với khuyến mãi có thời hạn.</div>
                </div>
                <div>
                    <label class="form-label" for="post-sort">Thứ tự</label>
                    <input class="form-control @error('sort_order') is-invalid @enderror" id="post-sort" name="sort_order" type="number" min="0" max="9999" value="{{ old('sort_order', $post->sort_order ?? 0) }}">
                    @error('sort_order')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Dùng để xếp câu hỏi thường gặp: số nhỏ hiện trước.</div>
                </div>
            </div>
        </div>

        <div class="card mb-4" data-event-only @if($typeValue !== 'event') hidden @endif>
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-calendar-event me-2"></i>Sự kiện</h2></div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="post-event-starts">Thời gian diễn ra</label>
                    <input class="form-control @error('event_starts_at') is-invalid @enderror" id="post-event-starts" name="event_starts_at" type="datetime-local" value="{{ $eventStartsAt }}" @required($typeValue === 'event')>
                    @error('event_starts_at')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="form-text">Bắt buộc với loại Sự kiện. Điều kiện tham gia ghi trong phần nội dung.</div>
                </div>
                <div>
                    <label class="form-label" for="post-event-location">Địa điểm</label>
                    <input class="form-control @error('event_location') is-invalid @enderror" id="post-event-location" name="event_location" maxlength="160" value="{{ old('event_location', $post->event_location ?? '') }}" placeholder="Tại quán">
                    @error('event_location')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
            </div>
        </div>

        <div class="card mb-4" data-post-only @if($typeValue === 'faq') hidden @endif>
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-search me-2"></i>SEO bài viết</h2></div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="post-meta-title">Tiêu đề SEO</label>
                    <input class="form-control" id="post-meta-title" name="meta_title" maxlength="160" value="{{ old('meta_title', $post->meta_title ?? '') }}" placeholder="{{ $post->title ?? 'Để trống dùng tiêu đề bài' }}">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="post-meta-description">Mô tả SEO</label>
                    <textarea class="form-control" id="post-meta-description" name="meta_description" maxlength="300" rows="3">{{ old('meta_description', $post->meta_description ?? '') }}</textarea>
                </div>
                <div>
                    <label class="form-label" for="post-robots-index">Chỉ mục tìm kiếm</label>
                    <select class="form-select" id="post-robots-index" name="robots_index">
                        <option value="1" @selected((string) old('robots_index', $post->robots_index ?? '1') === '1')>Cho phép index, follow</option>
                        <option value="0" @selected((string) old('robots_index', $post->robots_index ?? '1') === '0')>Noindex, nofollow</option>
                    </select>
                </div>
            </div>
        </div>

        <div class="card" data-post-only @if($typeValue === 'faq') hidden @endif>
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-image me-2"></i>Ảnh bìa</h2></div>
            <div class="card-body">
                <div class="ratio ratio-16x9 rounded-3 overflow-hidden border bg-body-secondary mb-3">
                    <img @if($hasImage) src="{{ asset($post->image_path) }}" @else hidden @endif alt="Ảnh bìa bài viết" class="object-fit-cover" data-image-preview>
                    <span data-image-empty @if($hasImage) hidden @endif><span class="d-flex h-100 align-items-center justify-content-center text-muted fs-2"><i class="bi bi-image"></i></span></span>
                </div>
                <label class="form-label" for="post-image">{{ $hasImage ? 'Đổi ảnh' : 'Thêm ảnh' }}</label>
                <input class="form-control form-control-sm @error('image') is-invalid @enderror" id="post-image" name="image" type="file" accept="image/jpeg,image/png,image/webp">
                @error('image')<div class="invalid-feedback">{{ $message }}</div>@enderror
                <div class="form-text">JPG, PNG hoặc WebP, tối đa 4 MB. Ảnh ngang hiển thị đẹp nhất.</div>
                @if($hasImage)
                <div class="form-check mt-2">
                    <input class="form-check-input" type="checkbox" id="post-remove-image" name="remove_image" value="1" @checked(old('remove_image'))>
                    <label class="form-check-label" for="post-remove-image">Xóa ảnh bìa hiện tại</label>
                </div>
                @endif
            </div>
        </div>
    </div>
</div>
<div class="mt-4 d-flex flex-wrap gap-2">
    <button class="btn btn-primary"><i class="bi bi-check-lg me-1"></i> Lưu bài viết</button>
    <a class="btn btn-outline-secondary" href="{{ $backUrl }}">Quay lại</a>
</div>
</form>
@push('head')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const type = document.getElementById('post-type');
    const eventStarts = document.getElementById('post-event-starts');
    const sync = () => {
        const isEvent = type.value === 'event';
        const isFaq = type.value === 'faq';
        document.querySelectorAll('[data-event-only]').forEach((element) => { element.hidden = !isEvent; });
        document.querySelectorAll('[data-post-only]').forEach((element) => { element.hidden = isFaq; });
        document.querySelectorAll('[data-faq-label]').forEach((label) => { label.textContent = isFaq ? label.dataset.faqLabel : label.dataset.postLabel; });
        eventStarts.required = isEvent;
    };
    type.addEventListener('change', sync);
    sync();

    const preview = document.querySelector('[data-image-preview]');
    const empty = document.querySelector('[data-image-empty]');
    const remove = document.getElementById('post-remove-image');
    const original = preview.getAttribute('src');
    const showPreview = (src) => {
        preview.hidden = !src;
        empty.hidden = !!src;
        if (src) { preview.src = src; }
    };
    document.getElementById('post-image').addEventListener('change', (event) => {
        const file = event.target.files[0];
        if (!file) { showPreview(remove && remove.checked ? '' : original); return; }
        if (remove) { remove.checked = false; }
        showPreview(URL.createObjectURL(file));
    });
    if (remove) {
        remove.addEventListener('change', () => {
            if (remove.checked) { document.getElementById('post-image').value = ''; }
            showPreview(remove.checked ? '' : original);
        });
    }
});
</script>
@endpush
@endsection
