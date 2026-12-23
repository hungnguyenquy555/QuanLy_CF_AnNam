@extends('layouts.metis')
@section('title', 'Thực đơn · '.$shop['shop_name'])
@section('topbar', 'Thực đơn')
@section('content')
@php $isFiltered = filled($filters['q'] ?? null) || filled($filters['category_id'] ?? null) || filled($filters['status'] ?? null); @endphp
<x-page-header title="Thực đơn" subtitle="Món, giá và tình trạng bán. Bấm vào món để sửa size, topping và ảnh.">
    <button class="btn btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#manage-categories" aria-expanded="false" aria-controls="manage-categories"><i class="bi bi-tags me-1"></i> Danh mục ({{ $categories->count() }})</button>
    <button class="btn btn-primary" type="button" data-bs-toggle="collapse" data-bs-target="#add-product" aria-expanded="{{ $errors->any() ? 'true' : 'false' }}" aria-controls="add-product"><i class="bi bi-plus-lg me-1"></i> Thêm món</button>
</x-page-header>

<div class="collapse" id="manage-categories">
    <div class="card mb-4">
        <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-tags me-2"></i>Danh mục thực đơn</h2></div>
        <div class="card-body">
            <p class="text-muted small">Thứ tự nhỏ hiện trước trên menu khách. Biểu tượng là một emoji ngắn (☕, 🍵, 🥤…).</p>
            <form method="post" action="{{ route('admin.categories.store') }}" class="row g-2 align-items-end mb-3">@csrf
                <div class="col-md-6"><label class="form-label small" for="category-name">Tên danh mục mới</label><input class="form-control form-control-sm" id="category-name" name="name" maxlength="80" required placeholder="Ví dụ: Bánh ngọt"></div>
                <div class="col-md-3"><label class="form-label small" for="category-icon">Biểu tượng</label><input class="form-control form-control-sm" id="category-icon" name="icon" maxlength="16" placeholder="🍰"></div>
                <div class="col-md-3 d-grid"><button class="btn btn-sm btn-primary">Thêm danh mục</button></div>
            </form>
            <div class="row g-2">
                @foreach($categories as $category)
                @php $categoryProductCount = $categoryCounts[$category->id] ?? 0; @endphp
                <div class="col-md-6 col-xl-4">
                    <form method="post" action="{{ route('admin.categories.update', $category->id) }}" class="d-flex gap-1 align-items-center border rounded p-2">@csrf
                        <input class="form-control form-control-sm text-center" style="max-width:3.2rem" name="icon" maxlength="16" value="{{ $category->icon }}" aria-label="Biểu tượng">
                        <input class="form-control form-control-sm" name="name" maxlength="80" value="{{ $category->name }}" required aria-label="Tên danh mục">
                        <input class="form-control form-control-sm" style="max-width:4rem" name="sort_order" type="number" min="0" max="1000" value="{{ $category->sort_order }}" aria-label="Thứ tự" title="Thứ tự">
                        <span class="badge text-bg-light border" title="Số món">{{ $categoryProductCount }}</span>
                        <button class="btn btn-sm btn-outline-primary" title="Lưu"><i class="bi bi-check2"></i></button>
                        <button class="btn btn-sm btn-outline-danger" formaction="{{ route('admin.categories.delete', $category->id) }}" @disabled($categoryProductCount > 0) title="{{ $categoryProductCount > 0 ? 'Còn món trong danh mục' : 'Xóa danh mục' }}" onclick="return confirm('Xóa danh mục {{ $category->name }}?')"><i class="bi bi-trash"></i></button>
                    </form>
                </div>
                @endforeach
            </div>
        </div>
    </div>
</div>

<div class="collapse {{ $errors->any() ? 'show' : '' }}" id="add-product">
    <div class="card mb-4">
        <div class="card-header"><h2 class="h6 mb-0">Thêm món mới</h2></div>
        <div class="card-body">
            <form method="post" action="/admin/products" enctype="multipart/form-data" class="row g-2 align-items-end">@csrf
                <div class="col-md-3"><label class="form-label" for="new-product-name">Tên món</label><input class="form-control" id="new-product-name" name="name" maxlength="120" value="{{ old('name') }}" required></div>
                <div class="col-md-3">
                    <label class="form-label" for="new-product-category">Danh mục</label>
                    <select class="form-select" id="new-product-category" name="category_id" required>@foreach($categories as $category)<option value="{{ $category->id }}" @selected(old('category_id') == $category->id)>{{ $category->icon }} {{ $category->name }}</option>@endforeach</select>
                </div>
                <div class="col-md-2"><label class="form-label" for="new-product-price">Giá (VND)</label><input class="form-control" id="new-product-price" name="price" type="number" min="0" max="100000000" value="{{ old('price') }}" required></div>
                <div class="col-md-4"><label class="form-label" for="new-product-image">Ảnh món</label><input class="form-control" id="new-product-image" name="image" type="file" accept="image/jpeg,image/png,image/webp"></div>
                <div class="col-md-10"><label class="form-label" for="new-product-description">Mô tả</label><input class="form-control" id="new-product-description" name="description" maxlength="1000" value="{{ old('description') }}" placeholder="Hương vị, thành phần nổi bật…"></div>
                <div class="col-md-2 d-grid"><button class="btn btn-primary">Lưu món</button></div>
            </form>
            <div class="form-text">Sau khi lưu, bạn sẽ được chuyển tới trang của món để thêm size và topping.</div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <form method="get" action="{{ route('admin.products') }}" class="row g-2 align-items-center">
            <div class="col-lg-5">
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input class="form-control" type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Tìm tên món..." aria-label="Tìm tên món">
                </div>
            </div>
            <div class="col-sm-6 col-lg-3">
                <select class="form-select" name="category_id" aria-label="Lọc theo danh mục">
                    <option value="">Tất cả danh mục</option>
                    @foreach($categories as $category)<option value="{{ $category->id }}" @selected(($filters['category_id'] ?? '') == $category->id)>{{ $category->icon }} {{ $category->name }}</option>@endforeach
                </select>
            </div>
            <div class="col-sm-6 col-lg-2">
                <select class="form-select" name="status" aria-label="Lọc theo tình trạng">
                    <option value="">Mọi tình trạng</option>
                    <option value="available" @selected(($filters['status'] ?? '') === 'available')>Đang bán</option>
                    <option value="sold_out" @selected(($filters['status'] ?? '') === 'sold_out')>Tạm hết</option>
                    <option value="deleted" @selected($showDeleted)>Món đã xóa ({{ $deletedCount }})</option>
                </select>
            </div>
            <div class="col-lg-2 d-flex gap-2">
                <button class="btn btn-outline-secondary flex-grow-1" type="submit">Lọc</button>
                @if($isFiltered)<a class="btn btn-link px-1 text-nowrap" href="{{ route('admin.products') }}">Bỏ lọc</a>@endif
            </div>
        </form>
    </div>
    <div class="px-3 py-2 border-bottom small text-muted">
        @if($showDeleted)
            {{ $products->count() }} món đã xóa khỏi thực đơn. Các món này không hiện ở màn quầy, menu QR và website, nhưng vẫn giữ trong đơn cũ và báo cáo.
        @else
            {{ $isFiltered ? 'Tìm thấy '.$products->count().' / '.$totalProducts.' món' : $totalProducts.' món' }} · {{ $products->whereNull('image_path')->count() }} món chưa có ảnh.
            @if($deletedCount > 0)· <a href="{{ route('admin.products', ['status' => 'deleted']) }}">Món đã xóa ({{ $deletedCount }})</a>@endif
        @endif
    </div>
    @if($products->isEmpty())
        <div class="card-body"><div class="empty-state"><i class="bi bi-journal-x"></i><strong>Không có món phù hợp</strong><span>{{ $isFiltered ? 'Thử đổi từ khóa hoặc bỏ lọc.' : 'Bấm “Thêm món” để tạo món đầu tiên.' }}</span></div></div>
    @else
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th class="ps-3">Món</th><th>Danh mục</th><th class="text-end">Giá gốc</th><th class="text-center">Size</th><th class="text-center">Topping</th><th>Tình trạng</th><th class="text-end pe-3"></th></tr></thead>
            <tbody>
            @foreach($products as $product)
                <tr>
                    <td class="ps-3">
                        <div class="d-flex align-items-center gap-3">
                            @if($product->image_path)
                                <img src="{{ asset($product->image_path) }}" alt="" width="44" height="44" class="thumb flex-shrink-0" loading="lazy">
                            @else
                                <span class="rounded bg-body-secondary d-inline-flex align-items-center justify-content-center flex-shrink-0 text-muted" style="width:44px;height:44px"><i class="bi bi-image"></i></span>
                            @endif
                            <div>
                                @if($showDeleted)<span class="fw-semibold text-body">{{ $product->name }}</span>@else<a class="fw-semibold text-body" href="{{ route('admin.products.edit', $product->id) }}">{{ $product->name }}</a>@endif
                                @if($product->is_demo)<span class="badge bg-warning-subtle text-warning-emphasis ms-1">Mẫu</span>@endif
                                @if($product->description)<div class="small text-muted text-truncate" style="max-width:260px">{{ $product->description }}</div>@endif
                            </div>
                        </div>
                    </td>
                    <td>{{ $product->category_icon }} {{ $product->category }}</td>
                    <td class="text-end text-nowrap">{{ number_format($product->price,0,',','.') }} ₫</td>
                    <td class="text-center">{{ $sizeCounts[$product->id] ?? 0 }}</td>
                    <td class="text-center">{{ $toppingCounts[$product->id] ?? 0 }}</td>
                    @if($showDeleted)
                        <td><span class="badge bg-danger-subtle text-danger-emphasis">Đã xóa {{ \Illuminate\Support\Carbon::parse($product->discontinued_at)->format('d/m/Y') }}</span></td>
                        <td class="text-end pe-3">
                            <form method="post" action="{{ route('admin.products.restore', $product->id) }}" class="d-inline">@csrf
                                <button class="btn btn-sm btn-outline-primary text-nowrap"><i class="bi bi-arrow-counterclockwise"></i> Khôi phục</button>
                            </form>
                        </td>
                    @else
                        <td><span class="badge {{ $product->available ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' }}">{{ $product->available ? 'Đang bán' : 'Tạm hết' }}</span></td>
                        <td class="text-end pe-3 text-nowrap">
                            <a class="btn btn-sm btn-light" href="{{ route('admin.products.edit', $product->id) }}"><i class="bi bi-pencil"></i> Sửa</a>
                            <form method="post" action="{{ route('admin.products.delete', $product->id) }}" class="d-inline" data-confirm-delete="{{ $product->name }}">@csrf
                                <button class="btn btn-sm btn-outline-danger" title="Xóa món khỏi thực đơn" aria-label="Xóa {{ $product->name }}"><i class="bi bi-trash"></i> Xóa</button>
                            </form>
                        </td>
                    @endif
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    @endif
</div>
<script>
document.querySelectorAll('[data-confirm-delete]').forEach((form) => {
    form.addEventListener('submit', (event) => {
        if (! confirm('Xóa món "' + form.dataset.confirmDelete + '" khỏi thực đơn?\n\nMón sẽ biến mất khỏi màn quầy, menu QR và website. Đơn cũ và báo cáo vẫn giữ nguyên; bạn có thể khôi phục trong mục "Món đã xóa".')) {
            event.preventDefault();
        }
    });
});
</script>
@endsection
