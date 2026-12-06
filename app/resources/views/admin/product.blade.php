@extends('layouts.metis')
@section('title', $product->name.' · Thực đơn · '.$shop['shop_name'])
@section('topbar', 'Thực đơn')
@section('content')
<x-page-header :title="$product->name" :subtitle="$product->category" :back="['url' => route('admin.products'), 'label' => 'Thực đơn']">
    <x-slot:meta>
        <span class="badge {{ $product->available ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' }}">{{ $product->available ? 'Đang bán' : 'Tạm hết' }}</span>
        @if($product->is_demo)<span class="badge bg-warning-subtle text-warning-emphasis">Mẫu</span>@endif
    </x-slot:meta>
</x-page-header>

<div class="row g-4">
    <div class="col-xl-5">
        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-info-circle me-2"></i>Thông tin món</h2></div>
            <div class="card-body">
                <form method="post" action="/admin/products/{{ $product->id }}/update" enctype="multipart/form-data">@csrf
                    <div class="d-flex gap-3 align-items-start mb-3">
                        @if($product->image_path)
                            <img src="{{ asset($product->image_path) }}" alt="Ảnh {{ $product->name }}" width="96" height="96" class="rounded-3 object-fit-cover border flex-shrink-0">
                        @else
                            <span class="rounded bg-body-secondary d-inline-flex align-items-center justify-content-center flex-shrink-0 text-muted fs-2" style="width:96px;height:96px"><i class="bi bi-image"></i></span>
                        @endif
                        <div class="flex-grow-1" style="min-width:0">
                            <label class="form-label" for="product-image">{{ $product->image_path ? 'Đổi ảnh' : 'Thêm ảnh' }}</label>
                            <input class="form-control form-control-sm" id="product-image" name="image" type="file" accept="image/jpeg,image/png,image/webp">
                            <div class="form-text">JPG, PNG hoặc WebP, tối đa 4 MB. Ảnh vuông hiển thị đẹp nhất.</div>
                            @if($product->image_path)<div class="form-check mt-1"><input class="form-check-input" type="checkbox" name="remove_image" value="1" id="remove-image"><label class="form-check-label small" for="remove-image">Bỏ ảnh hiện tại</label></div>@endif
                        </div>
                    </div>
                    <div class="mb-3"><label class="form-label" for="product-name">Tên món</label><input class="form-control" id="product-name" name="name" maxlength="120" value="{{ $product->name }}" required></div>
                    <div class="row g-3 mb-3">
                        <div class="col-sm-6"><label class="form-label" for="product-category">Danh mục</label><select class="form-select" id="product-category" name="category_id" required>@foreach($categories as $category)<option value="{{ $category->id }}" @selected($product->category_id == $category->id)>{{ $category->icon }} {{ $category->name }}</option>@endforeach</select></div>
                        <div class="col-sm-6"><label class="form-label" for="product-price">Giá gốc (VND)</label><input class="form-control" id="product-price" name="price" type="number" min="0" max="100000000" value="{{ $product->price }}" required></div>
                    </div>
                    <div class="mb-3"><label class="form-label" for="product-description">Mô tả</label><textarea class="form-control" id="product-description" name="description" maxlength="1000" rows="3">{{ $product->description }}</textarea></div>
                    @php
                        $fromThisForm = old('category_id') !== null;
                        $newUntil = old('new_until', ($product->new_until ?? null) ? \Carbon\Carbon::parse($product->new_until)->format('Y-m-d') : '');
                    @endphp
                    <fieldset class="border-top pt-3 mb-3">
                        <legend class="fs-6 fw-semibold mb-2"><i class="bi bi-globe2 me-2"></i>Trên website</legend>
                        <div class="mb-3"><label class="form-label" for="product-ingredients">Thành phần</label><textarea class="form-control" id="product-ingredients" name="ingredients" maxlength="500" rows="2" placeholder="Ví dụ: cà phê Robusta, sữa đặc, đá">{{ old('ingredients', $product->ingredients ?? '') }}</textarea></div>
                        <div class="mb-3"><label class="form-label" for="product-allergens">Có thể gây dị ứng</label><input class="form-control" id="product-allergens" name="allergens" maxlength="255" value="{{ old('allergens', $product->allergens ?? '') }}" placeholder="Ví dụ: sữa bò, đậu phộng"></div>
                        <div class="row g-3 align-items-end">
                            <div class="col-sm-6"><label class="form-label" for="product-new-until">Nhãn "Mới" đến hết ngày</label><input class="form-control" id="product-new-until" name="new_until" type="date" value="{{ $newUntil }}"></div>
                            <div class="col-sm-6"><div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="is_featured" value="1" id="product-featured" @checked($fromThisForm ? (bool) old('is_featured') : (bool) ($product->is_featured ?? false))><label class="form-check-label" for="product-featured">Món nổi bật</label></div></div>
                        </div>
                        <div class="form-text">Thành phần và dị ứng hiện ở trang món. Món nổi bật và món mới (còn hạn nhãn "Mới") hiện ở trang chủ khi đang bán. Để trống ngày nếu không phải món mới.</div>
                    </fieldset>
                    <div class="mb-4">
                        <label class="form-label" for="product-available">Tình trạng</label>
                        <select class="form-select" id="product-available" name="available"><option value="1" @selected($product->available)>Đang bán</option><option value="0" @selected(!$product->available)>Tạm hết</option></select>
                    </div>
                    <button class="btn btn-primary"><i class="bi bi-check2 me-1"></i> Lưu thông tin món</button>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0"><i class="bi bi-journal-check me-2"></i>Công thức (cho 1 ly)</h2>
                <a class="small" href="{{ route('admin.inventory') }}">Sửa trong Kho</a>
            </div>
            @if($recipes->isEmpty())
                <div class="card-body"><p class="text-muted small mb-0">Món chưa có công thức nên không trừ kho khi bán.</p></div>
            @else
                <ul class="list-group list-group-flush">
                    @foreach($recipes as $recipe)
                        <li class="list-group-item d-flex justify-content-between"><span>{{ $recipe->ingredient_name }}@if($recipe->size_name) <span class="badge text-bg-light border">Size {{ $recipe->size_name }}</span>@endif</span><span class="text-muted">{{ number_format($recipe->quantity_milli/1000, 3, ',', '.') }} {{ $recipe->unit }}</span></li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>

    <div class="col-xl-7">
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0"><i class="bi bi-arrows-angle-expand me-2"></i>Size</h2>
                <span class="badge text-bg-light border">{{ $sizes->count() }} size</span>
            </div>
            <div class="card-body">
                <p class="text-muted small">Khi có size, khách phải chọn một size và giá size thay cho giá gốc.</p>
                @if($sizes->isNotEmpty())
                <div class="table-responsive mb-3">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th>Tên size</th><th>Giá (VND)</th><th>Tình trạng</th><th></th></tr></thead>
                        <tbody>
                        @foreach($sizes as $size)
                            <tr>
                                <td><input form="size-{{ $size->id }}" class="form-control form-control-sm" name="name" value="{{ $size->name }}" maxlength="40" required aria-label="Tên size"></td>
                                <td><input form="size-{{ $size->id }}" class="form-control form-control-sm" name="price" type="number" min="0" max="100000000" value="{{ $size->price }}" required aria-label="Giá size"></td>
                                <td><select form="size-{{ $size->id }}" class="form-select form-select-sm" name="available" aria-label="Tình trạng size"><option value="1" @selected($size->available)>Đang bán</option><option value="0" @selected(!$size->available)>Tạm hết</option></select></td>
                                <td class="text-end"><form id="size-{{ $size->id }}" method="post" action="{{ route('admin.sizes.update', $size->id) }}">@csrf <button class="btn btn-sm btn-outline-secondary text-nowrap">Lưu</button></form></td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                @endif
                <form method="post" action="{{ route('admin.sizes.add', $product->id) }}" class="row g-2 align-items-end">@csrf
                    <div class="col-sm-5"><label class="form-label small" for="new-size-name">Size mới</label><input class="form-control form-control-sm" id="new-size-name" name="name" maxlength="40" placeholder="Ví dụ: M" required></div>
                    <div class="col-sm-4"><label class="form-label small" for="new-size-price">Giá (VND)</label><input class="form-control form-control-sm" id="new-size-price" name="price" type="number" min="0" max="100000000" required></div>
                    <div class="col-sm-3 d-grid"><button class="btn btn-sm btn-primary"><i class="bi bi-plus-lg"></i> Thêm size</button></div>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0"><i class="bi bi-plus-circle me-2"></i>Topping</h2>
                <span class="badge text-bg-light border">{{ $toppings->count() }} topping</span>
            </div>
            <div class="card-body">
                <p class="text-muted small">Khách chỉ thấy topping sau khi bạn thêm và đặt giá.</p>
                @if($toppings->isNotEmpty())
                <div class="table-responsive mb-3">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th>Tên topping</th><th>Giá (VND)</th><th>Tình trạng</th><th></th></tr></thead>
                        <tbody>
                        @foreach($toppings as $topping)
                            <tr>
                                <td><input form="topping-{{ $topping->id }}" class="form-control form-control-sm" name="name" value="{{ $topping->name }}" maxlength="60" required aria-label="Tên topping"></td>
                                <td><input form="topping-{{ $topping->id }}" class="form-control form-control-sm" name="price" type="number" min="0" max="100000000" value="{{ $topping->price }}" required aria-label="Giá topping"></td>
                                <td><select form="topping-{{ $topping->id }}" class="form-select form-select-sm" name="available" aria-label="Tình trạng topping"><option value="1" @selected($topping->available)>Đang bán</option><option value="0" @selected(!$topping->available)>Tạm hết</option></select></td>
                                <td class="text-end"><form id="topping-{{ $topping->id }}" method="post" action="{{ route('admin.toppings.update', $topping->id) }}">@csrf <button class="btn btn-sm btn-outline-secondary text-nowrap">Lưu</button></form></td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                @endif
                <form method="post" action="{{ route('admin.toppings.add', $product->id) }}" class="row g-2 align-items-end">@csrf
                    <div class="col-sm-5"><label class="form-label small" for="new-topping-name">Topping mới</label><input class="form-control form-control-sm" id="new-topping-name" name="name" maxlength="60" required></div>
                    <div class="col-sm-4"><label class="form-label small" for="new-topping-price">Giá (VND)</label><input class="form-control form-control-sm" id="new-topping-price" name="price" type="number" min="0" max="100000000" required></div>
                    <div class="col-sm-3 d-grid"><button class="btn btn-sm btn-primary"><i class="bi bi-plus-lg"></i> Thêm topping</button></div>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection
