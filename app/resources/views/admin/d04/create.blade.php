@extends('layouts.metis')
@section('title', 'Tạo Combo mới · '.$shop['shop_name'])
@section('topbar', 'Tạo Combo mới')

@section('content')
@php
    use App\Domains\Shared\MoneyService;
    use Illuminate\Support\Str;
    $oldItems = old('items', [['product_id' => '', 'product_size_id' => '', 'quantity' => 1]]);
    $oldChannels = old('channels', array_keys($availableChannels));
    $initialChoiceGroups = array_values((array) old('choice_groups', []));
@endphp

<x-page-header
    title="Tạo Combo mới"
    subtitle="Thiết lập gói combo với thành phần cố định, biến thể size, nhóm món tự chọn, lịch áp dụng và kênh bán."
    :back="['url' => route('d04.index'), 'label' => 'Danh sách combo']"
/>

@if($products->isEmpty())
    <div class="card">
        <div class="card-body text-center py-5">
            <div class="fw-semibold text-muted">Chưa có dữ liệu sản phẩm</div>
            <div class="small text-muted mt-1">Vui lòng tạo sản phẩm đang kinh doanh trước khi tạo combo.</div>
        </div>
    </div>
@else
<form method="post" action="{{ route('d04.store') }}" class="row g-4">
    @csrf
    <input type="hidden" name="form_submitted" value="1">
    <input type="hidden" name="channels_present" value="1">
    <input type="hidden" name="request_key" value="{{ old('request_key', (string) Str::uuid()) }}">

    <div class="col-lg-8">
        <div class="card mb-4">
            <div class="card-header">
                <h2 class="h6 mb-0"><i class="bi bi-box2-heart me-2"></i>Thông tin chung</h2>
            </div>
            <div class="card-body row g-3">
                <div class="col-md-7">
                    <label class="form-label" for="d04-name">Tên combo <span class="text-danger">*</span></label>
                    <input class="form-control" id="d04-name" name="name" maxlength="120" value="{{ old('name') }}" required placeholder="Ví dụ: Combo Sáng Tỉnh Táo">
                </div>
                <div class="col-md-5">
                    <label class="form-label" for="d04-code">Mã combo</label>
                    <input class="form-control" id="d04-code" name="code" maxlength="40" value="{{ old('code') }}" placeholder="Tự động tạo nếu để trống">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="d04-price">Giá bán combo (VND) <span class="text-danger">*</span></label>
                    <input class="form-control" id="d04-price" name="price" type="number" min="0" max="100000000" step="1" value="{{ old('price') }}" required placeholder="65000">
                    <div class="form-text">Số nguyên VND, không dùng số thập phân.</div>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="d04-starts">Bắt đầu áp dụng</label>
                    <input class="form-control" id="d04-starts" name="starts_at" type="datetime-local" value="{{ old('starts_at') }}">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="d04-ends">Kết thúc áp dụng</label>
                    <input class="form-control" id="d04-ends" name="ends_at" type="datetime-local" value="{{ old('ends_at') }}">
                </div>
                <div class="col-12">
                    <label class="form-label" for="d04-desc">Mô tả combo</label>
                    <textarea class="form-control" id="d04-desc" name="description" rows="2" maxlength="1000" placeholder="Mô tả hiển thị trên Website và POS">{{ old('description') }}</textarea>
                </div>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0"><i class="bi bi-cup-straw me-2"></i>Thành phần cố định</h2>
                <button type="button" class="btn btn-sm btn-outline-primary" id="d04-add-item-btn">
                    <i class="bi bi-plus-lg me-1"></i> Thêm dòng món
                </button>
            </div>
            <div class="card-body">
                <div id="d04-fixed-items-list" class="d-flex flex-column gap-2">
                    @foreach($oldItems as $idx => $itemRow)
                        <div class="row g-2 align-items-end d04-item-row">
                            <div class="col-md-6">
                                <label class="form-label small mb-1">Sản phẩm</label>
                                <select class="form-select d04-product-select" name="items[{{ $idx }}][product_id]">
                                    <option value="">— Chọn sản phẩm —</option>
                                    @foreach($products as $product)
                                        <option value="{{ $product->id }}" @selected((string) ($itemRow['product_id'] ?? '') === (string) $product->id)>
                                            {{ $product->name }} ({{ MoneyService::formatVnd((int) $product->price) }})
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small mb-1">Biến thể Size</label>
                                <select class="form-select d04-size-select" name="items[{{ $idx }}][product_size_id]">
                                    <option value="">Mặc định / Không size</option>
                                    @foreach($sizesByProduct->flatten(1) as $size)
                                        <option value="{{ $size->id }}" data-product-id="{{ $size->product_id }}" @selected((string) ($itemRow['product_size_id'] ?? '') === (string) $size->id)>
                                            {{ $size->name }} ({{ MoneyService::formatVnd((int) $size->price) }})
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label small mb-1">Số lượng</label>
                                <input class="form-control" type="number" min="1" max="99" name="items[{{ $idx }}][quantity]" value="{{ $itemRow['quantity'] ?? 1 }}">
                            </div>
                            <div class="col-md-1 text-end">
                                <button type="button" class="btn btn-outline-danger btn-sm d04-remove-item" title="Xóa dòng">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0"><i class="bi bi-list-check me-2"></i>Nhóm món khách tự chọn</h2>
                <button type="button" class="btn btn-sm btn-outline-primary" id="d04-add-choice-group-btn">
                    <i class="bi bi-plus-lg me-1"></i> Thêm nhóm lựa chọn
                </button>
            </div>
            @include('admin.d04._choice-groups', ['initialChoiceGroups' => $initialChoiceGroups])
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card mb-4">
            <div class="card-header">
                <h2 class="h6 mb-0"><i class="bi bi-broadcast me-2"></i>Kênh bán & Trạng thái</h2>
            </div>
            <div class="card-body">
                <div class="mb-3">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" id="d04-active" name="active" value="1" @checked(old('active', '1'))>
                        <label class="form-check-label fw-semibold" for="d04-active">Kích hoạt bán ngay</label>
                    </div>
                    <div class="form-text">Tắt để lưu dưới dạng bản nháp chưa mở bán.</div>
                </div>

                <label class="form-label d-block">Kênh áp dụng</label>
                <div class="form-text mt-0 mb-2">“Tại bàn” gồm cả mã QR trên bàn. Món có nhiều size mà để “Mặc định” thì bán size đầu tiên đang có.</div>
                <div class="d-flex flex-column gap-2">
                    @foreach($availableChannels as $chKey => $chLabel)
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="channels[]" value="{{ $chKey }}" id="d04-ch-{{ $chKey }}" @checked(in_array($chKey, (array) $oldChannels, true))>
                            <label class="form-check-label" for="d04-ch-{{ $chKey }}">{{ $chLabel }}</label>
                        </div>
                    @endforeach
                </div>
            </div>
            <div class="card-footer d-flex justify-content-between">
                <a class="btn btn-outline-secondary" href="{{ route('d04.index') }}">Hủy</a>
                <button class="btn btn-primary" type="submit">
                    <i class="bi bi-check2-circle me-1"></i> Lưu combo
                </button>
            </div>
        </div>
    </div>
</form>

<template id="d04-fixed-item-template">
    <div class="row g-2 align-items-end d04-item-row">
        <div class="col-md-6">
            <label class="form-label small mb-1">Sản phẩm</label>
            <select class="form-select d04-product-select" name="items[__I__][product_id]">
                <option value="">— Chọn sản phẩm —</option>
                @foreach($products as $product)
                    <option value="{{ $product->id }}">
                        {{ $product->name }} ({{ MoneyService::formatVnd((int) $product->price) }})
                    </option>
                @endforeach
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small mb-1">Biến thể Size</label>
            <select class="form-select d04-size-select" name="items[__I__][product_size_id]">
                <option value="">Mặc định / Không size</option>
                @foreach($sizesByProduct->flatten(1) as $size)
                    <option value="{{ $size->id }}" data-product-id="{{ $size->product_id }}">
                        {{ $size->name }} ({{ MoneyService::formatVnd((int) $size->price) }})
                    </option>
                @endforeach
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label small mb-1">Số lượng</label>
            <input class="form-control" type="number" min="1" max="99" name="items[__I__][quantity]" value="1">
        </div>
        <div class="col-md-1 text-end">
            <button type="button" class="btn btn-outline-danger btn-sm d04-remove-item" title="Xóa dòng">
                <i class="bi bi-trash"></i>
            </button>
        </div>
    </div>
</template>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const container = document.getElementById('d04-fixed-items-list');
    const addBtn = document.getElementById('d04-add-item-btn');
    const tpl = document.getElementById('d04-fixed-item-template');
    if (!container || !addBtn || !tpl) return;

    let nextIndex = container.querySelectorAll('.d04-item-row').length;

    const filterSizes = (row) => {
        const prodSelect = row.querySelector('.d04-product-select');
        const sizeSelect = row.querySelector('.d04-size-select');
        if (!prodSelect || !sizeSelect) return;
        const pid = prodSelect.value;
        Array.from(sizeSelect.options).forEach((opt) => {
            if (!opt.value) {
                opt.hidden = false;
                return;
            }
            const match = opt.dataset.productId === pid;
            opt.hidden = !match;
            if (!match && opt.selected) {
                sizeSelect.value = '';
            }
        });
    };

    const wireRow = (row) => {
        filterSizes(row);
        row.querySelector('.d04-product-select')?.addEventListener('change', () => filterSizes(row));
        row.querySelector('.d04-remove-item')?.addEventListener('click', () => {
            row.remove();
        });
    };

    container.querySelectorAll('.d04-item-row').forEach(wireRow);

    addBtn.addEventListener('click', () => {
        const wrapper = document.createElement('div');
        wrapper.innerHTML = tpl.innerHTML.replaceAll('__I__', String(nextIndex++)).trim();
        const row = wrapper.firstElementChild;
        if (!row) return;
        container.appendChild(row);
        wireRow(row);
    });
});
</script>
@endif
@endsection
