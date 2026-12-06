@extends('layouts.metis')
@section('title', 'Quản lý sản phẩm (D02) · '.$shop['shop_name'])
@section('topbar', 'Quản lý sản phẩm')
@section('content')
@php
    $isFiltered = filled($filters['q'] ?? null) || filled($filters['category_id'] ?? null) || filled($filters['status'] ?? null);
@endphp
<x-page-header title="Quản lý sản phẩm" subtitle="Danh mục sản phẩm, giá bán, biến thể size, trạng thái kho và lịch bán.">
    @if($canEdit)
        <a class="btn btn-outline-secondary" href="{{ route('d02.bulk') }}"><i class="bi bi-check2-square me-1"></i> Cập nhật hàng loạt</a>
        <a class="btn btn-outline-secondary" href="{{ route('d02.import') }}"><i class="bi bi-file-earmark-arrow-up me-1"></i> Nhập Excel/CSV</a>
    @endif
    <div class="btn-group">
        <a class="btn btn-outline-secondary" href="{{ route('d02.export', array_filter($filters + ['format' => 'csv'])) }}"><i class="bi bi-download me-1"></i> Xuất CSV</a>
        <a class="btn btn-outline-secondary" href="{{ route('d02.export', array_filter($filters + ['format' => 'xlsx'])) }}">XLSX</a>
    </div>
    @if($canEdit)
        <a class="btn btn-primary" href="{{ route('d02.create') }}"><i class="bi bi-plus-lg me-1"></i> Thêm sản phẩm</a>
    @endif
</x-page-header>

<div class="card">
    <div class="card-header">
        <form method="get" action="{{ route('d02.index') }}" class="row g-2 align-items-center">
            <div class="col-lg-4">
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input class="form-control" type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Tìm tên hoặc mã SKU...">
                </div>
            </div>
            <div class="col-sm-6 col-lg-3">
                <select class="form-select" name="category_id" aria-label="Lọc danh mục">
                    <option value="">Tất cả danh mục</option>
                    @foreach($categories as $category)
                        <option value="{{ $category->id }}" @selected(($filters['category_id'] ?? '') == $category->id)>{{ $category->icon }} {{ $category->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-sm-6 col-lg-3">
                <select class="form-select" name="status" aria-label="Lọc trạng thái">
                    <option value="">Mọi trạng thái</option>
                    <option value="available" @selected(($filters['status'] ?? '') === 'available')>Đang bán</option>
                    <option value="sold_out" @selected(($filters['status'] ?? '') === 'sold_out')>Tạm hết</option>
                    <option value="draft" @selected(($filters['status'] ?? '') === 'draft')>Bản nháp</option>
                    <option value="discontinued" @selected(($filters['status'] ?? '') === 'discontinued')>Ngừng kinh doanh</option>
                    <option value="featured" @selected(($filters['status'] ?? '') === 'featured')>Nổi bật</option>
                    <option value="new" @selected(($filters['status'] ?? '') === 'new')>Sản phẩm mới</option>
                    <option value="seasonal" @selected(($filters['status'] ?? '') === 'seasonal')>Theo mùa</option>
                </select>
            </div>
            <div class="col-lg-2 d-flex gap-2">
                <button class="btn btn-outline-secondary flex-grow-1" type="submit">Lọc</button>
                @if($isFiltered)<a class="btn btn-link px-1 text-nowrap" href="{{ route('d02.index') }}">Bỏ lọc</a>@endif
            </div>
        </form>
    </div>

    <div class="px-3 py-2 border-bottom small text-muted d-flex justify-content-between flex-wrap gap-2">
        <span>{{ $isFiltered ? 'Tìm thấy '.$products->count().' / '.$totalProducts.' sản phẩm' : $totalProducts.' sản phẩm' }}</span>
        @if(!$canViewCost)
            <span><i class="bi bi-lock me-1"></i>Giá vốn và biên lợi nhuận chỉ hiển thị với tài khoản có quyền xem giá vốn.</span>
        @endif
    </div>

    @if($products->isEmpty())
        <div class="card-body">
            <div class="empty-state">
                <i class="bi bi-journal-x"></i>
                <strong>Chưa có sản phẩm phù hợp</strong>
                <span>{{ $isFiltered ? 'Thử thay đổi bộ lọc tìm kiếm.' : 'Bấm "Thêm sản phẩm" để tạo sản phẩm đầu tiên.' }}</span>
            </div>
        </div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                <tr>
                    <th class="ps-3">SKU</th>
                    <th>Sản phẩm</th>
                    <th>Danh mục</th>
                    <th class="text-end">Giá bán</th>
                    @if($canViewCost)
                        <th class="text-end">Giá vốn</th>
                        <th class="text-end">Biên gộp</th>
                    @endif
                    <th class="text-center">Size</th>
                    <th>Trạng thái bán</th>
                    <th>Khả dụng kho</th>
                    <th class="text-end pe-3">Thao tác</th>
                </tr>
                </thead>
                <tbody>
                @foreach($products as $product)
                    @php
                        $pid = (int) $product->id;
                        $bom = $bomMap[$pid] ?? ['has_recipe' => false, 'available' => true, 'max_servable' => null];
                        $cost = $costMap[$pid] ?? null;
                        $isDraft = !$product->available && $product->discontinued_at === null && $product->sold_out_reason === 'Bản nháp';
                    @endphp
                    <tr>
                        <td class="ps-3 font-monospace small">{{ $product->sku ?: 'chưa có dữ liệu' }}</td>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                @if($product->image_path)
                                    <img src="{{ asset($product->image_path) }}" alt="{{ $product->name }}" width="40" height="40" class="thumb flex-shrink-0">
                                @else
                                    <span class="rounded bg-body-secondary d-inline-flex align-items-center justify-content-center flex-shrink-0 text-muted" style="width:40px;height:40px"><i class="bi bi-image"></i></span>
                                @endif
                                <div>
                                    <a class="fw-semibold text-body" href="{{ route('d02.edit', $pid) }}">{{ $product->name }}</a>
                                    @if($product->is_featured)<span class="badge bg-warning-subtle text-warning-emphasis ms-1">Nổi bật</span>@endif
                                    @if($product->new_until && $product->new_until >= now()->toDateString())<span class="badge bg-info-subtle text-info-emphasis ms-1">Mới</span>@endif
                                    @if($product->short_description)<div class="small text-muted text-truncate" style="max-width:240px">{{ $product->short_description }}</div>@endif
                                </div>
                            </div>
                        </td>
                        <td>{{ $product->category_icon }} {{ $product->category }}</td>
                        <td class="text-end text-nowrap fw-semibold">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $product->price) }}</td>
                        @if($canViewCost)
                            <td class="text-end text-nowrap">
                                @if($cost && $cost['estimated_cost'] !== null)
                                    {{ \App\Domains\Shared\MoneyService::formatVnd((int) $cost['estimated_cost']) }}
                                @else
                                    <span class="text-muted small">chưa có dữ liệu</span>
                                @endif
                            </td>
                            <td class="text-end text-nowrap">
                                @if($cost && $cost['gross_margin_pct'] !== null)
                                    <span class="badge text-bg-light border">{{ $cost['gross_margin_pct'] }}%</span>
                                @else
                                    <span class="text-muted small">chưa có dữ liệu</span>
                                @endif
                            </td>
                        @endif
                        <td class="text-center">{{ $sizeCounts[$pid] ?? 0 }}</td>
                        <td>
                            @if($product->discontinued_at !== null)
                                <span class="badge bg-dark-subtle text-dark-emphasis">Ngừng kinh doanh</span>
                            @elseif($isDraft)
                                <span class="badge bg-warning-subtle text-warning-emphasis">Bản nháp</span>
                            @elseif($product->available)
                                <span class="badge bg-success-subtle text-success-emphasis">Đang bán</span>
                            @else
                                <span class="badge bg-secondary-subtle text-secondary-emphasis">{{ $product->sold_out_reason ?: 'Tạm hết' }}</span>
                            @endif
                        </td>
                        <td>
                            @if(!$bom['has_recipe'])
                                <span class="text-muted small">chưa có dữ liệu</span>
                            @elseif($bom['available'])
                                <span class="badge bg-success-subtle text-success-emphasis">Đủ (tối đa {{ $bom['max_servable'] }})</span>
                            @else
                                <span class="badge bg-danger-subtle text-danger-emphasis">Thiếu nguyên liệu</span>
                            @endif
                        </td>
                        <td class="text-end pe-3">
                            <a class="btn btn-sm btn-light text-nowrap" href="{{ route('d02.edit', $pid) }}"><i class="bi bi-pencil"></i> Chi tiết</a>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
