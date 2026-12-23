@extends('layouts.metis')
@section('title', 'Sửa danh mục: '.$category->name.' · '.$shop['shop_name'])
@section('topbar', 'Chỉnh sửa danh mục')

@section('content')
<x-page-header
    title="Chỉnh sửa danh mục: {{ $category->name }}"
    subtitle="Mã: {{ $category->code ?? '—' }} · Đường dẫn: /{{ $category->slug ?? '—' }} · Đang có {{ $category->product_count }} sản phẩm."
    :back="['url' => route('d01.index'), 'label' => 'Danh sách danh mục']"
/>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header">
                <h2 class="h6 mb-0"><i class="bi bi-pencil-square me-2"></i>Thông tin danh mục</h2>
            </div>
            <div class="card-body">
                <form method="post" action="{{ route('d01.update', $category->id) }}" enctype="multipart/form-data" class="row g-3">
                    @csrf
                    <input type="hidden" name="form_submitted" value="1">
                    <input type="hidden" name="channels_present" value="1">

                    <div class="col-md-6">
                        <label class="form-label" for="edit-name">Tên danh mục <span class="text-danger">*</span></label>
                        <input class="form-control" id="edit-name" name="name" maxlength="80" value="{{ old('name', $category->name) }}" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="edit-code">Mã danh mục</label>
                        <input class="form-control" id="edit-code" name="code" maxlength="40" value="{{ old('code', $category->code) }}">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="edit-slug">Đường dẫn web</label>
                        <input class="form-control" id="edit-slug" name="slug" maxlength="120" value="{{ old('slug', $category->slug) }}">
                    </div>

                    <div class="col-md-6">
                        <label class="form-label" for="edit-parent">Danh mục cha</label>
                        <select class="form-select" id="edit-parent" name="parent_id">
                            <option value="">— Danh mục gốc —</option>
                            @foreach($eligibleParents as $parent)
                                <option value="{{ $parent->id }}" @selected((string) old('parent_id', $category->parent_id) === (string) $parent->id)>
                                    {{ $parent->name }}
                                </option>
                            @endforeach
                        </select>
                        <div class="form-text">Hệ thống tự động loại trừ các danh mục con để chống vòng lặp cha - con.</div>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="edit-sort-order">Thứ tự hiển thị</label>
                        <input class="form-control" id="edit-sort-order" name="sort_order" type="number" min="0" max="100000" value="{{ old('sort_order', $category->sort_order) }}">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="edit-icon">Biểu tượng</label>
                        <input class="form-control" id="edit-icon" name="icon" maxlength="16" value="{{ old('icon', $category->icon) }}">
                    </div>

                    <div class="col-12">
                        <label class="form-label" for="edit-description">Mô tả danh mục</label>
                        <textarea class="form-control" id="edit-description" name="description" rows="2" maxlength="255">{{ old('description', $category->description) }}</textarea>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label" for="edit-image">Thay ảnh danh mục</label>
                        <input class="form-control" id="edit-image" name="image" type="file" accept="image/jpeg,image/png,image/webp">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="edit-image-alt">Mô tả ảnh (Alt text)</label>
                        <input class="form-control" id="edit-image-alt" name="image_alt" maxlength="160" value="{{ old('image_alt', $category->image_alt) }}">
                    </div>

                    @if($category->image_path)
                        <div class="col-12">
                            <div class="d-flex align-items-center gap-3 p-2 border rounded">
                                <img src="{{ asset($category->image_path) }}" alt="{{ $category->image_alt ?: $category->name }}" width="64" height="64" class="rounded object-fit-cover">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" id="edit-remove-image" name="remove_image" value="1">
                                    <label class="form-check-label text-danger" for="edit-remove-image">Xóa ảnh hiện tại</label>
                                </div>
                            </div>
                        </div>
                    @endif

                    <div class="col-12">
                        <label class="form-label d-block">Kênh bán hàng được phép hiển thị</label>
                        <div class="d-flex flex-wrap gap-3">
                            @php $selectedChannels = old('channels', $category->channels_list); @endphp
                            @foreach($availableChannels as $channelKey => $channelLabel)
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="channels[]" value="{{ $channelKey }}" id="edit-ch-{{ $channelKey }}" @checked(in_array($channelKey, (array) $selectedChannels, true))>
                                    <label class="form-check-label" for="edit-ch-{{ $channelKey }}">{{ $channelLabel }}</label>
                                </div>
                            @endforeach
                        </div>
                    </div>

                    <div class="col-12 d-flex flex-wrap gap-4">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="edit-active" name="active" value="1" @checked(old('active', $category->active))>
                            <label class="form-check-label" for="edit-active">Hiển thị danh mục</label>
                        </div>
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="edit-featured" name="is_featured" value="1" @checked(old('is_featured', $category->is_featured))>
                            <label class="form-check-label" for="edit-featured">Đánh dấu nổi bật trang chủ</label>
                        </div>
                    </div>

                    <div class="col-12 d-flex justify-content-between pt-2">
                        <a class="btn btn-outline-secondary" href="{{ route('d01.index') }}">Quay lại</a>
                        <button class="btn btn-primary" type="submit">
                            <i class="bi bi-check2 me-1"></i> Cập nhật danh mục
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card">
            <div class="card-header">
                <h2 class="h6 mb-0"><i class="bi bi-info-circle me-2"></i>Trạng thái liên kết</h2>
            </div>
            <div class="card-body">
                <dl class="row mb-0 small">
                    <dt class="col-6 text-muted">Số món thuộc danh mục</dt>
                    <dd class="col-6 fw-semibold">{{ $category->product_count }}</dd>
                    <dt class="col-6 text-muted">Số danh mục con</dt>
                    <dd class="col-6 fw-semibold">{{ $category->child_count }}</dd>
                    <dt class="col-6 text-muted">Trạng thái</dt>
                    <dd class="col-6">{{ $category->active ? 'Đang hiện' : 'Đang ẩn' }}</dd>
                    <dt class="col-6 text-muted">Nổi bật</dt>
                    <dd class="col-6">{{ $category->is_featured ? 'Có' : 'Không' }}</dd>
                </dl>
                @if($category->product_count > 0 || $category->child_count > 0)
                    <div class="alert alert-warning mt-3 mb-0 small">
                        Không thể xóa danh mục này vì đang có dữ liệu tham chiếu. Bạn có thể chọn <strong>Ẩn danh mục</strong> để ngừng hiển thị mà vẫn giữ lịch sử.
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
