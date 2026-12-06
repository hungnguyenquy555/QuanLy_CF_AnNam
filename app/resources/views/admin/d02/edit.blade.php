@extends('layouts.metis')
@section('title', $product->name.' · Sản phẩm (D02) · '.$shop['shop_name'])
@section('topbar', 'Chi tiết sản phẩm')
@section('content')
@php
    $isDraft = !$product->available && $product->discontinued_at === null && $product->sold_out_reason === 'Bản nháp';
    $daysMap = [1 => 'T2', 2 => 'T3', 3 => 'T4', 4 => 'T5', 5 => 'T6', 6 => 'T7', 7 => 'CN'];
@endphp
<x-page-header :title="$product->name" :subtitle="'SKU: '.($product->sku ?: 'chưa có dữ liệu').' · '.$product->category" :back="['url' => route('d02.index'), 'label' => 'Danh sách sản phẩm']">
    <x-slot:meta>
        @if($product->discontinued_at !== null)
            <span class="badge bg-dark-subtle text-dark-emphasis">Ngừng kinh doanh</span>
        @elseif($isDraft)
            <span class="badge bg-warning-subtle text-warning-emphasis">Bản nháp</span>
        @elseif($product->available)
            <span class="badge bg-success-subtle text-success-emphasis">Đang bán</span>
        @else
            <span class="badge bg-secondary-subtle text-secondary-emphasis">{{ $product->sold_out_reason ?: 'Tạm hết' }}</span>
        @endif

        @if($bomStatus['has_recipe'])
            <span class="badge {{ $bomStatus['available'] ? 'bg-info-subtle text-info-emphasis' : 'bg-danger-subtle text-danger-emphasis' }}">
                {{ $bomStatus['available'] ? 'Kho đủ (tối đa '.$bomStatus['max_servable'].')' : 'Kho thiếu nguyên liệu' }}
            </span>
        @endif
    </x-slot:meta>

    @if($canEdit)
        @if(!$product->available && $product->discontinued_at === null)
            <form method="post" action="{{ route('d02.publish', $product->id) }}">@csrf
                <button class="btn btn-success"><i class="bi bi-check-circle me-1"></i> Xuất bản</button>
            </form>
        @endif
        <form method="post" action="{{ route('d02.duplicate', $product->id) }}">@csrf
            <button class="btn btn-outline-secondary"><i class="bi bi-copy me-1"></i> Sao chép</button>
        </form>
        @if($product->discontinued_at === null)
            <form method="post" action="{{ route('d02.discontinue', $product->id) }}" onsubmit="return confirm('Ngừng kinh doanh sản phẩm này? Đơn hàng cũ vẫn được giữ nguyên.')">@csrf
                <button class="btn btn-outline-danger"><i class="bi bi-slash-circle me-1"></i> Ngừng bán</button>
            </form>
        @else
            <form method="post" action="{{ route('d02.restore', $product->id) }}">@csrf
                <button class="btn btn-outline-primary"><i class="bi bi-arrow-counterclockwise me-1"></i> Khôi phục nháp</button>
            </form>
        @endif
    @endif
</x-page-header>

@if(!$sellability['sellable'])
    <div class="alert alert-warning">
        <strong><i class="bi bi-exclamation-triangle me-1"></i>Sản phẩm hiện chưa thể nhận đơn:</strong>
        {{ implode(' · ', $sellability['reasons']) }}
    </div>
@endif

<div class="row g-4">
    <div class="col-xl-6">
        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-info-circle me-2"></i>Thông tin chung, thành phần & lịch bán</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('d02.update', $product->id) }}" enctype="multipart/form-data">
                    @csrf
                    <div class="row g-3">
                        <div class="col-sm-4">
                            <label class="form-label" for="sku">Mã SKU</label>
                            <input class="form-control font-monospace" id="sku" name="sku" maxlength="40" value="{{ old('sku', $product->sku) }}" required>
                        </div>
                        <div class="col-sm-8">
                            <label class="form-label" for="name">Tên sản phẩm</label>
                            <input class="form-control" id="name" name="name" maxlength="120" value="{{ old('name', $product->name) }}" required>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label" for="category_id">Danh mục</label>
                            <select class="form-select" id="category_id" name="category_id" required>
                                @foreach($categories as $category)
                                    <option value="{{ $category->id }}" @selected(old('category_id', $product->category_id) == $category->id)>{{ $category->icon }} {{ $category->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label" for="price">Giá bán cơ sở (VND)</label>
                            <input class="form-control" id="price" name="price" type="number" min="0" max="100000000" value="{{ old('price', $product->price) }}" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="price_change_reason">Lý do đổi giá (nếu có thay đổi giá)</label>
                            <input class="form-control form-control-sm" id="price_change_reason" name="price_change_reason" maxlength="255" placeholder="Ví dụ: Điều chỉnh theo giá nguyên liệu">
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="short_description">Mô tả ngắn</label>
                            <input class="form-control" id="short_description" name="short_description" maxlength="255" value="{{ old('short_description', $product->short_description) }}">
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="description">Mô tả chi tiết</label>
                            <textarea class="form-control" id="description" name="description" rows="3" maxlength="5000">{{ old('description', $product->description) }}</textarea>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label" for="ingredients">Thành phần công khai</label>
                            <textarea class="form-control" id="ingredients" name="ingredients" rows="2" maxlength="500">{{ old('ingredients', $product->ingredients) }}</textarea>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label" for="allergens">Thông tin dị ứng</label>
                            <textarea class="form-control" id="allergens" name="allergens" rows="2" maxlength="255">{{ old('allergens', $product->allergens) }}</textarea>
                        </div>

                        <div class="col-sm-6">
                            <label class="form-label" for="available">Trạng thái bán thủ công</label>
                            <select class="form-select" id="available" name="available">
                                <option value="1" @selected(old('available', $product->available))>Đang bán</option>
                                <option value="0" @selected(!old('available', $product->available))>Tạm hết / Ngừng nhận</option>
                            </select>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label" for="sold_out_reason">Lý do tạm hết (nếu khóa)</label>
                            <input class="form-control" id="sold_out_reason" name="sold_out_reason" maxlength="255" value="{{ old('sold_out_reason', $product->sold_out_reason) }}">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label" for="sold_out_until">Tạm hết đến (nếu cần)</label>
                            <input class="form-control" id="sold_out_until" name="sold_out_until" type="datetime-local" value="{{ old('sold_out_until', isset($saleHours['sold_out_until']) ? \Illuminate\Support\Str::replace(' ', 'T', (string) $saleHours['sold_out_until']) : '') }}">
                        </div>

                        <div class="col-sm-4">
                            <label class="form-label" for="sort_order">Thứ tự</label>
                            <input class="form-control" id="sort_order" name="sort_order" type="number" min="0" value="{{ old('sort_order', $product->sort_order) }}">
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label" for="new_until">Nhãn "Mới" đến ngày</label>
                            <input class="form-control" id="new_until" name="new_until" type="date" value="{{ old('new_until', $product->new_until) }}">
                        </div>
                        <div class="col-sm-4 d-flex align-items-end">
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="checkbox" id="is_featured" name="is_featured" value="1" @checked(old('is_featured', $product->is_featured))>
                                <label class="form-check-label" for="is_featured">Sản phẩm nổi bật</label>
                            </div>
                        </div>

                        <div class="col-sm-6">
                            <label class="form-label" for="season_start">Mùa bán từ ngày</label>
                            <input class="form-control" id="season_start" name="season_start" type="date" value="{{ old('season_start', $product->season_start) }}">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label" for="season_end">Mùa bán đến ngày</label>
                            <input class="form-control" id="season_end" name="season_end" type="date" value="{{ old('season_end', $product->season_end) }}">
                        </div>

                        <div class="col-sm-6">
                            <label class="form-label" for="sale_start">Khung giờ bán từ</label>
                            <input class="form-control" id="sale_start" name="sale_hours[start]" type="time" value="{{ old('sale_hours.start', $saleHours['start'] ?? '') }}">
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label" for="sale_end">Khung giờ bán đến</label>
                            <input class="form-control" id="sale_end" name="sale_hours[end]" type="time" value="{{ old('sale_hours.end', $saleHours['end'] ?? '') }}">
                        </div>

                        <div class="col-12">
                            <label class="form-label">Ngày trong tuần được bán (để trống = cả tuần)</label>
                            <div class="d-flex flex-wrap gap-3">
                                @foreach($daysMap as $dayNum => $dayLabel)
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" name="sale_hours[days][]" value="{{ $dayNum }}" id="day-{{ $dayNum }}" @checked(in_array($dayNum, $saleHours['days'] ?? [], true))>
                                        <label class="form-check-label" for="day-{{ $dayNum }}">{{ $dayLabel }}</label>
                                    </div>
                                @endforeach
                            </div>
                        </div>

                        <div class="col-12">
                            <label class="form-label">Kênh bán cho phép (để trống = mọi kênh)</label>
                            <div class="d-flex flex-wrap gap-3">
                                @foreach($channels as $cKey => $cLabel)
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" name="sale_hours[channels][]" value="{{ $cKey }}" id="sc-{{ $cKey }}" @checked(in_array($cKey, $saleHours['channels'] ?? [], true))>
                                        <label class="form-check-label" for="sc-{{ $cKey }}">{{ $cLabel }}</label>
                                    </div>
                                @endforeach
                            </div>
                        </div>

                        <div class="col-12">
                            <label class="form-label" for="sale_exceptions">Ngày ngoại lệ ngừng bán (YYYY-MM-DD, cách nhau dấu phẩy)</label>
                            <input class="form-control" id="sale_exceptions" name="sale_hours[exceptions]" value="{{ implode(', ', $saleHours['exceptions'] ?? []) }}" placeholder="2026-01-01, 2026-02-17">
                        </div>

                        <div class="col-12">
                            <label class="form-label" for="related_product_ids">Sản phẩm liên quan gợi ý (loại trừ món ngừng bán)</label>
                            <select class="form-select" id="related_product_ids" name="related_product_ids[]" multiple size="4">
                                @foreach($candidateRelated as $cand)
                                    <option value="{{ $cand->id }}" @selected(in_array((int) $cand->id, $relatedIds, true))>{{ $cand->sku }} — {{ $cand->name }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="col-12">
                            <label class="form-label" for="image">Ảnh đại diện</label>
                            <input class="form-control" id="image" name="image" type="file" accept="image/jpeg,image/png,image/webp">
                            @if($product->image_path)
                                <div class="d-flex align-items-center gap-3 mt-2">
                                    <img src="{{ asset($product->image_path) }}" alt="{{ $product->name }}" width="64" height="64" class="rounded border object-fit-cover">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" name="remove_image" value="1" id="remove_image">
                                        <label class="form-check-label small" for="remove_image">Gỡ ảnh đại diện</label>
                                    </div>
                                </div>
                            @endif
                        </div>
                    </div>
                    @if($canEdit)
                        <div class="mt-4 d-flex gap-2">
                            <button class="btn btn-primary" type="submit"><i class="bi bi-check2 me-1"></i> Lưu thay đổi</button>
                        </div>
                    @endif
                </form>

                @if($canEdit && !$hasOrders)
                    <form method="post" action="{{ route('d02.destroy', $product->id) }}" class="mt-3 pt-3 border-top" onsubmit="return confirm('Xóa hẳn bản nháp chưa từng phát sinh đơn này?')">
                        @csrf @method('DELETE')
                        <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash me-1"></i> Xóa bản nháp chưa có đơn</button>
                    </form>
                @endif
            </div>
        </div>

        @if($canViewCost && $costAnalysis)
            <div class="card mb-4">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h2 class="h6 mb-0"><i class="bi bi-cash-coin me-2"></i>Giá vốn & biên lợi nhuận</h2>
                    <a class="small" href="{{ route('d02.cost', $product->id) }}">Xem chi tiết</a>
                </div>
                <div class="card-body">
                    <div class="row text-center g-2">
                        <div class="col-4 border-end">
                            <div class="small text-muted">Giá vốn BOM</div>
                            <div class="fw-semibold">{{ $costAnalysis['estimated_cost'] !== null ? \App\Domains\Shared\MoneyService::formatVnd($costAnalysis['estimated_cost']) : 'chưa có dữ liệu' }}</div>
                        </div>
                        <div class="col-4 border-end">
                            <div class="small text-muted">Lợi nhuận gộp</div>
                            <div class="fw-semibold">{{ $costAnalysis['gross_profit'] !== null ? \App\Domains\Shared\MoneyService::formatVnd($costAnalysis['gross_profit']) : 'chưa có dữ liệu' }}</div>
                        </div>
                        <div class="col-4">
                            <div class="small text-muted">Biên lợi nhuận</div>
                            <div class="fw-semibold">{{ $costAnalysis['gross_margin_pct'] !== null ? $costAnalysis['gross_margin_pct'].'%' : 'chưa có dữ liệu' }}</div>
                        </div>
                    </div>
                </div>
            </div>
        @endif
    </div>

    <div class="col-xl-6">
        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-arrows-angle-expand me-2"></i>Giá bán theo Size (D02.14)</h2></div>
            <div class="card-body">
                @if($sizes->isNotEmpty())
                    <form method="post" action="{{ route('d02.sizes.save', $product->id) }}" class="mb-3">
                        @csrf
                        <div class="table-responsive">
                            <table class="table table-sm align-middle">
                                <thead><tr><th>Size</th><th>Giá (VND)</th><th>Bán</th><th>Thứ tự</th></tr></thead>
                                <tbody>
                                @foreach($sizes as $idx => $size)
                                    <tr>
                                        <td>
                                            <input type="hidden" name="sizes[{{ $idx }}][id]" value="{{ $size->id }}">
                                            <input class="form-control form-control-sm" name="sizes[{{ $idx }}][name]" value="{{ $size->name }}" required>
                                        </td>
                                        <td><input class="form-control form-control-sm" name="sizes[{{ $idx }}][price]" type="number" min="0" value="{{ $size->price }}" required></td>
                                        <td>
                                            <select class="form-select form-select-sm" name="sizes[{{ $idx }}][available]">
                                                <option value="1" @selected($size->available)>Bán</option>
                                                <option value="0" @selected(!$size->available)>Tạm hết</option>
                                            </select>
                                        </td>
                                        <td><input class="form-control form-control-sm" style="width:70px" name="sizes[{{ $idx }}][sort_order]" type="number" min="0" value="{{ $size->sort_order }}"></td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                        <div class="input-group input-group-sm">
                            <input class="form-control" name="reason" placeholder="Lý do đổi giá size (nếu có)">
                            @if($canEdit)<button class="btn btn-outline-primary">Lưu các size</button>@endif
                        </div>
                    </form>
                @endif

                @if($canEdit)
                    <form method="post" action="{{ route('d02.sizes.save', $product->id) }}" class="row g-2 align-items-end border-top pt-3">
                        @csrf
                        <div class="col-sm-2"><label class="form-label small" for="new-size-name">Tên size mới</label><input class="form-control form-control-sm" id="new-size-name" name="sizes[0][name]" placeholder="L" required></div>
                        <div class="col-sm-3">
                            <label class="form-label small" for="new-size-mode">Cách tính</label>
                            <select class="form-select form-select-sm" id="new-size-mode" name="sizes[0][price_mode]">
                                <option value="absolute">Giá tuyệt đối</option>
                                <option value="delta">Chênh lệch giá gốc</option>
                            </select>
                        </div>
                        <div class="col-sm-2"><label class="form-label small" for="new-size-price">Giá tuyệt đối</label><input class="form-control form-control-sm" id="new-size-price" name="sizes[0][price]" type="number" min="0" placeholder="{{ (int) $product->price }}"></div>
                        <div class="col-sm-2"><label class="form-label small" for="new-size-delta">Chênh lệch (±)</label><input class="form-control form-control-sm" id="new-size-delta" name="sizes[0][price_delta]" type="number" placeholder="5000"></div>
                        <div class="col-sm-3 d-grid"><button class="btn btn-sm btn-primary"><i class="bi bi-plus-lg"></i> Thêm size</button></div>
                    </form>
                @endif
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-shop me-2"></i>Giá theo kênh bán hàng (D02.15)</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('d02.channel_prices.save', $product->id) }}" class="row g-2 align-items-end">
                    @csrf
                    @foreach($channels as $cKey => $cLabel)
                        <div class="col-sm-4">
                            <label class="form-label small" for="cp-{{ $cKey }}">{{ $cLabel }}</label>
                            <input class="form-control form-control-sm" id="cp-{{ $cKey }}" name="channel_prices[{{ $cKey }}]" type="number" min="0" value="{{ $channelPrices[$cKey] ?? '' }}" placeholder="Theo giá gốc">
                        </div>
                    @endforeach
                    @if($canEdit)
                        <div class="col-12 mt-2"><button class="btn btn-sm btn-outline-primary">Lưu giá theo kênh</button></div>
                    @endif
                </form>
                <div class="form-text mt-2">Giá theo cơ sở (D02.16) được hoãn sang giai đoạn đa chi nhánh theo SRS mục 4; hiện dùng fallback về giá kênh/giá gốc.</div>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-images me-2"></i>Bộ ảnh sản phẩm (D02.10)</h2></div>
            <div class="card-body">
                @if($images->isNotEmpty())
                    <div class="row g-2 mb-3">
                        @foreach($images as $img)
                            <div class="col-sm-6">
                                <div class="border rounded p-2 d-flex gap-2 align-items-center">
                                    <img src="{{ asset($img->path) }}" alt="{{ $img->alt_text ?: $product->name }}" width="56" height="56" class="rounded object-fit-cover flex-shrink-0">
                                    <div class="flex-grow-1 min-w-0">
                                        <div class="small text-truncate">{{ $img->alt_text ?: 'Chưa có alt' }}</div>
                                        <div class="d-flex gap-1 mt-1">
                                            @if($canEdit)
                                                @if($product->image_path !== $img->path)
                                                    <form method="post" action="{{ route('d02.images.primary', [$product->id, $img->id]) }}">@csrf
                                                        <button class="btn btn-xs btn-outline-primary py-0 px-1 small">Làm ảnh chính</button>
                                                    </form>
                                                @else
                                                    <span class="badge bg-primary-subtle text-primary-emphasis">Ảnh chính</span>
                                                @endif
                                                <form method="post" action="{{ route('d02.images.delete', [$product->id, $img->id]) }}">@csrf @method('DELETE')
                                                    <button class="btn btn-xs btn-outline-danger py-0 px-1 small">Xóa</button>
                                                </form>
                                            @endif
                                        </div>
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                    @if($canEdit && $images->count() > 0)
                        <form method="post" action="{{ route('d02.images.reorder', $product->id) }}" class="mb-3 border-top pt-3">
                            @csrf
                            <div class="small fw-semibold mb-2">Sắp xếp thứ tự & alt text</div>
                            @foreach($images as $img)
                                <div class="row g-2 align-items-center mb-1">
                                    <div class="col-3 col-sm-2">
                                        <input class="form-control form-control-sm" type="number" min="0" max="1000" name="positions[{{ $img->id }}]" value="{{ $loop->iteration }}" aria-label="Vị trí ảnh {{ $loop->iteration }}">
                                    </div>
                                    <div class="col-9 col-sm-10">
                                        <input class="form-control form-control-sm" name="alt_texts[{{ $img->id }}]" maxlength="160" value="{{ $img->alt_text }}" placeholder="Mô tả ảnh (alt)" aria-label="Alt ảnh {{ $loop->iteration }}">
                                    </div>
                                </div>
                            @endforeach
                            <button class="btn btn-sm btn-outline-primary mt-1">Lưu thứ tự ảnh</button>
                        </form>
                    @endif
                @else
                    <p class="text-muted small">Chưa có ảnh trong bộ ảnh.</p>
                @endif

                @if($canEdit)
                    <form method="post" action="{{ route('d02.images.store', $product->id) }}" enctype="multipart/form-data" class="row g-2 align-items-end">
                        @csrf
                        <div class="col-sm-6"><label class="form-label small">Thêm ảnh</label><input class="form-control form-control-sm" type="file" name="images[]" multiple accept="image/jpeg,image/png,image/webp" required></div>
                        <div class="col-sm-4"><label class="form-label small">Alt text</label><input class="form-control form-control-sm" name="alt_texts[]" maxlength="160"></div>
                        <div class="col-sm-2 d-grid"><button class="btn btn-sm btn-primary">Tải lên</button></div>
                    </form>
                @endif
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-cup-hot me-2"></i>Quầy pha chế & Công thức BOM (D02.26, D02.27)</h2></div>
            <div class="card-body">
                @if($canEdit)
                    <form method="post" action="{{ route('d02.recipe_link.update', $product->id) }}" class="row g-2 align-items-end mb-3">
                        @csrf
                        <div class="col-sm-5">
                            <label class="form-label small">Quầy pha chế</label>
                            <select class="form-select form-select-sm" name="station_code">
                                <option value="">-- Chưa chọn --</option>
                                @foreach($stations as $st)
                                    <option value="{{ $st->code }}" @selected($product->station_code === $st->code)>{{ $st->name }} ({{ $st->code }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-sm-4">
                            <label class="form-label small">Phiên bản công thức</label>
                            <select class="form-select form-select-sm" name="recipe_version_id">
                                <option value="">-- Giữ hiện tại --</option>
                                @foreach($recipeVersions as $rv)
                                    <option value="{{ $rv->id }}">v{{ $rv->version }} {{ $rv->reason ? '· '.$rv->reason : '' }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-sm-3 d-grid"><button class="btn btn-sm btn-outline-primary">Cập nhật liên kết</button></div>
                    </form>
                @endif

                @if($recipes->isEmpty())
                    <p class="text-muted small mb-0">Chưa gắn công thức pha chế (BOM).</p>
                @else
                    <ul class="list-group list-group-flush">
                        @foreach($recipes as $recipe)
                            <li class="list-group-item d-flex justify-content-between px-0">
                                <span>{{ $recipe->ingredient_name }} @if($recipe->size_name)<span class="badge text-bg-light border">{{ $recipe->size_name }}</span>@endif</span>
                                <span class="text-muted">{{ \App\Domains\Shared\InventoryService::format((int) $recipe->quantity_milli) }} {{ $recipe->unit }} (v{{ $recipe->version ?? 1 }})</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-clock-history me-2"></i>Lịch sử thay đổi giá (D02.28)</h2></div>
            @if($priceHistories->isEmpty())
                <div class="card-body text-muted small">Chưa có lịch sử thay đổi giá.</div>
            @else
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead><tr><th class="ps-3">Thời điểm</th><th>Biến thể</th><th class="text-end">Giá cũ</th><th class="text-end">Giá mới</th><th class="pe-3">Người sửa / Lý do</th></tr></thead>
                        <tbody>
                        @foreach($priceHistories as $h)
                            <tr>
                                <td class="ps-3 small">{{ $h->effective_at ?? $h->created_at }}</td>
                                <td>{{ $h->size_name ?: 'Giá cơ sở' }}</td>
                                <td class="text-end">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $h->old_price) }}</td>
                                <td class="text-end fw-semibold">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $h->new_price) }}</td>
                                <td class="pe-3 small">{{ $h->changed_by_name ?: 'Hệ thống' }} · {{ $h->reason }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
</div>
@endsection
