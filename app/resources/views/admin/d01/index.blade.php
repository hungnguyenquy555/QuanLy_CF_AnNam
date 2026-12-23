@extends('layouts.metis')
@section('title', 'Danh mục sản phẩm · '.$shop['shop_name'])
@section('topbar', 'Danh mục sản phẩm')

@section('content')
@php
    $canEdit = \App\Domains\Shared\RbacService::hasAnyRole(['owner', 'manager'])
        && \App\Domains\Shared\RbacService::allowed('catalog.edit');
    $isFiltered = filled($filters['q'] ?? '')
        || filled($filters['status'] ?? '')
        || ($filters['featured'] ?? '') !== ''
        || filled($filters['channel'] ?? '')
        || filled($filters['parent_id'] ?? '');
@endphp

<x-page-header
    title="Danh mục sản phẩm"
    subtitle="Quản lý cấu trúc cha - con, thứ tự hiển thị, hình ảnh, trạng thái nổi bật và kênh bán hàng."
>
    @if($canEdit)
        <button
            class="btn btn-primary"
            type="button"
            data-bs-toggle="collapse"
            data-bs-target="#d01-create-category"
            aria-expanded="{{ $errors->any() ? 'true' : 'false' }}"
            aria-controls="d01-create-category"
        >
            <i class="bi bi-plus-lg me-1"></i> Thêm danh mục
        </button>
    @endif
</x-page-header>

<div class="row g-3 mb-4">
    <div class="col-6 col-xl-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="small text-muted">Tổng danh mục</div>
                <div class="fs-4 fw-bold">{{ $stats['total'] }}</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="small text-muted">Đang hiển thị</div>
                <div class="fs-4 fw-bold text-success">{{ $stats['active'] }}</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="small text-muted">Đang ẩn</div>
                <div class="fs-4 fw-bold text-secondary">{{ $stats['hidden'] }}</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-xl-3">
        <div class="card h-100">
            <div class="card-body">
                <div class="small text-muted">Nổi bật trang chủ</div>
                <div class="fs-4 fw-bold text-warning">{{ $stats['featured'] }}</div>
            </div>
        </div>
    </div>
</div>

@if($canEdit)
<div class="collapse {{ $errors->any() ? 'show' : '' }}" id="d01-create-category">
    <div class="card mb-4">
        <div class="card-header">
            <h2 class="h6 mb-0"><i class="bi bi-folder-plus me-2"></i>Thêm danh mục mới</h2>
        </div>
        <div class="card-body">
            <form method="post" action="{{ route('d01.store') }}" enctype="multipart/form-data" class="row g-3">
                @csrf
                <input type="hidden" name="form_submitted" value="1">
                <input type="hidden" name="channels_present" value="1">
                <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">

                <div class="col-md-4">
                    <label class="form-label" for="d01-name">Tên danh mục <span class="text-danger">*</span></label>
                    <input class="form-control" id="d01-name" name="name" maxlength="80" value="{{ old('name') }}" required placeholder="Ví dụ: Cà phê đặc sản">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="d01-code">Mã danh mục</label>
                    <input class="form-control" id="d01-code" name="code" maxlength="40" value="{{ old('code') }}" placeholder="Tự sinh nếu để trống">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="d01-slug">Đường dẫn web</label>
                    <input class="form-control" id="d01-slug" name="slug" maxlength="120" value="{{ old('slug') }}" placeholder="ca-phe-dac-san">
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="d01-sort-order">Thứ tự</label>
                    <input class="form-control" id="d01-sort-order" name="sort_order" type="number" min="0" max="100000" value="{{ old('sort_order') }}" placeholder="Tự động">
                </div>

                <div class="col-md-4">
                    <label class="form-label" for="d01-parent">Danh mục cha</label>
                    <select class="form-select" id="d01-parent" name="parent_id">
                        <option value="">— Danh mục gốc —</option>
                        @foreach($allCategories as $option)
                            <option value="{{ $option->id }}" @selected(old('parent_id') == $option->id)>
                                {{ str_repeat('↳ ', $option->depth) }}{{ $option->name }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="d01-icon">Biểu tượng</label>
                    <input class="form-control" id="d01-icon" name="icon" maxlength="16" value="{{ old('icon') }}" placeholder="☕">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="d01-image">Hình ảnh danh mục</label>
                    <input class="form-control" id="d01-image" name="image" type="file" accept="image/jpeg,image/png,image/webp">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="d01-image-alt">Mô tả ảnh (Alt text)</label>
                    <input class="form-control" id="d01-image-alt" name="image_alt" maxlength="160" value="{{ old('image_alt') }}" placeholder="Ảnh minh họa danh mục">
                </div>

                <div class="col-md-6">
                    <label class="form-label" for="d01-description">Mô tả ngắn</label>
                    <input class="form-control" id="d01-description" name="description" maxlength="255" value="{{ old('description') }}" placeholder="Mô tả hiển thị trên menu và trang chủ">
                </div>
                <div class="col-md-6">
                    <label class="form-label d-block">Kênh bán hàng áp dụng</label>
                    <div class="d-flex flex-wrap gap-3 pt-1">
                        @php $oldChannels = old('channels', array_keys($availableChannels)); @endphp
                        @foreach($availableChannels as $channelKey => $channelLabel)
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="channels[]" value="{{ $channelKey }}" id="d01-new-ch-{{ $channelKey }}" @checked(in_array($channelKey, (array) $oldChannels, true))>
                                <label class="form-check-label small" for="d01-new-ch-{{ $channelKey }}">{{ $channelLabel }}</label>
                            </div>
                        @endforeach
                    </div>
                </div>

                <div class="col-md-8 d-flex align-items-center gap-4">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" id="d01-active" name="active" value="1" @checked(old('active', '1'))>
                        <label class="form-check-label" for="d01-active">Hiển thị danh mục</label>
                    </div>
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" id="d01-featured" name="is_featured" value="1" @checked(old('is_featured'))>
                        <label class="form-check-label" for="d01-featured">Danh mục nổi bật (Trang chủ)</label>
                    </div>
                </div>
                <div class="col-md-4 text-md-end">
                    <button class="btn btn-primary" type="submit">
                        <i class="bi bi-check2-circle me-1"></i> Lưu danh mục
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
@endif

<div class="card">
    <div class="card-header">
        <form method="get" action="{{ route('d01.index') }}" class="row g-2 align-items-center">
            <div class="col-lg-3">
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input class="form-control" type="search" name="q" value="{{ $filters['q'] }}" placeholder="Tìm tên, mã, đường dẫn..." aria-label="Tìm danh mục">
                </div>
            </div>
            <div class="col-sm-6 col-lg-2">
                <select class="form-select" name="status" aria-label="Lọc trạng thái">
                    <option value="">Mọi trạng thái</option>
                    <option value="active" @selected($filters['status'] === 'active')>Đang hiện</option>
                    <option value="inactive" @selected($filters['status'] === 'inactive')>Đang ẩn</option>
                </select>
            </div>
            <div class="col-sm-6 col-lg-2">
                <select class="form-select" name="featured" aria-label="Lọc nổi bật">
                    <option value="">Nổi bật: Tất cả</option>
                    <option value="1" @selected($filters['featured'] === '1')>Nổi bật</option>
                    <option value="0" @selected($filters['featured'] === '0')>Thường</option>
                </select>
            </div>
            <div class="col-sm-6 col-lg-2">
                <select class="form-select" name="channel" aria-label="Lọc theo kênh">
                    <option value="">Tất cả kênh</option>
                    @foreach($availableChannels as $channelKey => $channelLabel)
                        <option value="{{ $channelKey }}" @selected($filters['channel'] === $channelKey)>{{ $channelLabel }}</option>
                    @endforeach
                    <option value="none" @selected($filters['channel'] === 'none')>Chưa gán kênh</option>
                </select>
            </div>
            <div class="col-sm-6 col-lg-2">
                <select class="form-select" name="parent_id" aria-label="Lọc theo cấp cha">
                    <option value="">Tất cả cấp</option>
                    <option value="root" @selected($filters['parent_id'] === 'root')>Chỉ danh mục gốc</option>
                    @foreach($allCategories as $option)
                        <option value="{{ $option->id }}" @selected($filters['parent_id'] === (string) $option->id)>Con của: {{ $option->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-lg-1 d-flex gap-1">
                <button class="btn btn-outline-secondary w-100" type="submit">Lọc</button>
                @if($isFiltered)
                    <a class="btn btn-link px-1 text-nowrap" href="{{ route('d01.index') }}" title="Bỏ lọc"><i class="bi bi-x-lg"></i></a>
                @endif
            </div>
        </form>
    </div>

    <div class="px-3 py-2 border-bottom d-flex flex-wrap justify-content-between align-items-center gap-2 small text-muted">
        <span>
            {{ $isFiltered ? 'Tìm thấy '.$categories->count().' / '.$stats['total'].' danh mục' : $stats['total'].' danh mục' }}
        </span>
        @if($canEdit && $categories->isNotEmpty())
            <button class="btn btn-sm btn-outline-primary" type="submit" form="d01-reorder-form">
                <i class="bi bi-sort-numeric-down me-1"></i> Lưu thứ tự hiển thị
            </button>
        @endif
    </div>

    @if($categories->isEmpty())
        <div class="card-body">
            <div class="empty-state">
                <i class="bi bi-tags"></i>
                <strong>Chưa có dữ liệu danh mục</strong>
                <span>{{ $isFiltered ? 'Không tìm thấy danh mục phù hợp bộ lọc. Hãy thử đổi điều kiện tìm kiếm.' : 'Bấm "Thêm danh mục" để khởi tạo danh mục sản phẩm đầu tiên.' }}</span>
            </div>
        </div>
    @else
        @if($canEdit)
            <form id="d01-reorder-form" method="post" action="{{ route('d01.reorder') }}">@csrf</form>
        @endif
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th class="ps-3" style="width:90px">Thứ tự</th>
                        <th>Danh mục</th>
                        <th>Mã / đường dẫn</th>
                        <th class="text-center">Món</th>
                        <th>Kênh bán hàng</th>
                        <th class="text-center">Hiển thị</th>
                        <th class="text-center">Nổi bật</th>
                        <th class="text-end pe-3">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($categories as $category)
                    @php
                        $hasReferences = $category->product_count > 0 || $category->child_count > 0;
                    @endphp
                    <tr class="{{ $category->active ? '' : 'table-secondary opacity-75' }}">
                        <td class="ps-3">
                            @if($canEdit)
                                <input
                                    type="number"
                                    form="d01-reorder-form"
                                    name="orders[{{ $category->id }}]"
                                    value="{{ $category->sort_order }}"
                                    min="0"
                                    max="100000"
                                    class="form-control form-control-sm text-center"
                                    aria-label="Thứ tự {{ $category->name }}"
                                >
                            @else
                                <span class="badge text-bg-light border">{{ $category->sort_order }}</span>
                            @endif
                        </td>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                @if($category->depth > 0)
                                    <span class="text-muted small">{{ str_repeat('—', $category->depth) }}</span>
                                @endif
                                @if($category->image_path)
                                    <img
                                        src="{{ asset($category->image_path) }}"
                                        alt="{{ $category->image_alt ?: $category->name }}"
                                        width="40"
                                        height="40"
                                        class="rounded object-fit-cover flex-shrink-0 border"
                                    >
                                @else
                                    <span class="rounded bg-body-secondary d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width:40px;height:40px">
                                        {{ $category->icon ?: '🏷️' }}
                                    </span>
                                @endif
                                <div>
                                    <div class="fw-semibold">
                                        @if($category->icon && $category->image_path)
                                            <span class="me-1">{{ $category->icon }}</span>
                                        @endif
                                        {{ $category->name }}
                                    </div>
                                    @if($category->parent_name)
                                        <div class="small text-muted">Thuộc: {{ $category->parent_name }}</div>
                                    @endif
                                    @if($category->description)
                                        <div class="small text-muted text-truncate" style="max-width:260px">{{ $category->description }}</div>
                                    @endif
                                </div>
                            </div>
                        </td>
                        <td>
                            <div class="small"><code>{{ $category->code ?? '—' }}</code></div>
                            <div class="small text-muted">/{{ $category->slug ?? '—' }}</div>
                        </td>
                        <td class="text-center">
                            <span class="badge text-bg-light border">{{ $category->product_count }} món</span>
                            @if($category->child_count > 0)
                                <div class="small text-muted mt-1">{{ $category->child_count }} con</div>
                            @endif
                        </td>
                        <td>
                            @if($category->channels_list === [])
                                <span class="badge bg-secondary-subtle text-secondary-emphasis">Chưa bật kênh</span>
                            @else
                                <div class="d-flex flex-wrap gap-1">
                                    @foreach($category->channels_list as $ch)
                                        <span class="badge bg-info-subtle text-info-emphasis">{{ $availableChannels[$ch] ?? $ch }}</span>
                                    @endforeach
                                </div>
                            @endif
                        </td>
                        <td class="text-center">
                            @if($canEdit)
                                <form method="post" action="{{ route('d01.toggle-active', $category->id) }}" class="d-inline">
                                    @csrf
                                    <button type="submit" class="btn btn-sm {{ $category->active ? 'btn-outline-success' : 'btn-outline-secondary' }}">
                                        {{ $category->active ? 'Đang hiện' : 'Đang ẩn' }}
                                    </button>
                                </form>
                            @else
                                <span class="badge {{ $category->active ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' }}">
                                    {{ $category->active ? 'Đang hiện' : 'Đang ẩn' }}
                                </span>
                            @endif
                        </td>
                        <td class="text-center">
                            @if($canEdit)
                                <form method="post" action="{{ route('d01.toggle-featured', $category->id) }}" class="d-inline">
                                    @csrf
                                    <button type="submit" class="btn btn-sm {{ $category->is_featured ? 'btn-warning' : 'btn-outline-secondary' }}" title="Đổi trạng thái nổi bật">
                                        <i class="bi {{ $category->is_featured ? 'bi-star-fill' : 'bi-star' }}"></i>
                                    </button>
                                </form>
                            @else
                                @if($category->is_featured)
                                    <span class="badge bg-warning-subtle text-warning-emphasis">Nổi bật</span>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            @endif
                        </td>
                        <td class="text-end pe-3 text-nowrap">
                            @if($canEdit)
                                <a class="btn btn-sm btn-light" href="{{ route('d01.edit', $category->id) }}">
                                    <i class="bi bi-pencil"></i> Sửa
                                </a>
                                <form method="post" action="{{ route('d01.destroy', $category->id) }}" class="d-inline" onsubmit="return confirm('Xác nhận xóa danh mục {{ addslashes($category->name) }}?')">
                                    @csrf
                                    <button
                                        type="submit"
                                        class="btn btn-sm btn-outline-danger"
                                        @disabled($hasReferences)
                                        title="{{ $hasReferences ? 'Danh mục còn sản phẩm hoặc danh mục con tham chiếu' : 'Xóa danh mục' }}"
                                    >
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </form>
                            @else
                                <span class="small text-muted">Chỉ xem</span>
                            @endif
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
