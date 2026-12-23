@extends('layouts.metis')
@section('title', 'Thêm sản phẩm mới · '.$shop['shop_name'])
@section('topbar', 'Thêm sản phẩm mới')
@section('content')
<x-page-header title="Thêm sản phẩm mới" subtitle="Tạo sản phẩm mới với mã SKU, danh mục, giá bán VND và trạng thái nháp hoặc xuất bản." :back="['url' => route('d02.index'), 'label' => 'Danh sách sản phẩm']" />

<div class="card">
    <div class="card-body">
        <form method="post" action="{{ route('d02.store') }}" enctype="multipart/form-data">
            @csrf
            <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::uuid() }}">
            <div class="row g-3">
                <div class="col-md-3">
                    <label class="form-label" for="sku">Mã SKU</label>
                    <input class="form-control font-monospace" id="sku" name="sku" maxlength="40" value="{{ old('sku') }}" placeholder="Tự sinh nếu để trống">
                </div>
                <div class="col-md-5">
                    <label class="form-label" for="name">Tên sản phẩm <span class="text-danger">*</span></label>
                    <input class="form-control" id="name" name="name" maxlength="120" value="{{ old('name') }}" required>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="category_id">Danh mục <span class="text-danger">*</span></label>
                    <select class="form-select" id="category_id" name="category_id" required>
                        @foreach($categories as $category)
                            <option value="{{ $category->id }}" @selected(old('category_id') == $category->id)>{{ $category->icon }} {{ $category->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="price">Giá bán cơ sở (VND) <span class="text-danger">*</span></label>
                    <input class="form-control" id="price" name="price" type="number" min="0" max="100000000" step="1" value="{{ old('price', 0) }}" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="status">Trạng thái khởi tạo</label>
                    <select class="form-select" id="status" name="status">
                        <option value="draft" @selected(old('status', 'draft') === 'draft')>Bản nháp (chưa mở bán)</option>
                        <option value="published" @selected(old('status') === 'published')>Xuất bản ngay</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="station_code">Quầy pha chế</label>
                    <select class="form-select" id="station_code" name="station_code">
                        <option value="">-- Chưa chọn --</option>
                        @foreach($stations as $station)
                            <option value="{{ $station->code }}" @selected(old('station_code') === $station->code)>{{ $station->name }} ({{ $station->code }})</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="sort_order">Thứ tự hiển thị</label>
                    <input class="form-control" id="sort_order" name="sort_order" type="number" min="0" value="{{ old('sort_order', 0) }}">
                </div>
                <div class="col-md-12">
                    <label class="form-label" for="short_description">Mô tả ngắn (trên thẻ menu)</label>
                    <input class="form-control" id="short_description" name="short_description" maxlength="255" value="{{ old('short_description') }}">
                </div>
                <div class="col-md-12">
                    <label class="form-label" for="description">Mô tả chi tiết (đã lọc mã độc)</label>
                    <textarea class="form-control" id="description" name="description" rows="3" maxlength="5000">{{ old('description') }}</textarea>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="ingredients">Thành phần công khai (khách nhìn thấy, không phải công thức pha)</label>
                    <textarea class="form-control" id="ingredients" name="ingredients" rows="2" maxlength="500">{{ old('ingredients') }}</textarea>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="allergens">Thông tin dị ứng / nhiễm chéo</label>
                    <textarea class="form-control" id="allergens" name="allergens" rows="2" maxlength="255">{{ old('allergens') }}</textarea>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="image">Ảnh đại diện</label>
                    <input class="form-control" id="image" name="image" type="file" accept="image/jpeg,image/png,image/webp">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="image_alt">Alt text ảnh đại diện</label>
                    <input class="form-control" id="image_alt" name="image_alt" maxlength="160" value="{{ old('image_alt') }}">
                </div>
                <div class="col-md-4 d-flex align-items-end">
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" name="is_featured" value="1" id="is_featured" @checked(old('is_featured'))>
                        <label class="form-check-label" for="is_featured">Đánh dấu sản phẩm nổi bật</label>
                    </div>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="new_until">Nhãn "Mới" đến hết ngày</label>
                    <input class="form-control" id="new_until" name="new_until" type="date" value="{{ old('new_until') }}">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="season_start">Mùa bán từ ngày</label>
                    <input class="form-control" id="season_start" name="season_start" type="date" value="{{ old('season_start') }}">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="season_end">Mùa bán đến ngày</label>
                    <input class="form-control" id="season_end" name="season_end" type="date" value="{{ old('season_end') }}">
                </div>
            </div>
            <div class="mt-4 d-flex gap-2">
                <button class="btn btn-primary" type="submit"><i class="bi bi-check2 me-1"></i> Tạo sản phẩm</button>
                <a class="btn btn-outline-secondary" href="{{ route('d02.index') }}">Hủy</a>
            </div>
        </form>
    </div>
</div>
@endsection
