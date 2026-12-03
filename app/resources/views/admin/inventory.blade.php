@extends('layouts.metis')
@section('title', 'Kho & công thức · '.$shop['shop_name'])
@section('topbar', 'Kho & công thức')
@section('content')
@php
    $qty = fn ($milli) => \App\Support\Stock::format((int) $milli);
    $money = fn ($value) => number_format((float) $value, 0, ',', '.').' ₫';
    $movementBadges = ['purchase' => 'bg-success-subtle text-success-emphasis', 'consume' => 'bg-primary-subtle text-primary-emphasis', 'waste' => 'bg-danger-subtle text-danger-emphasis', 'stocktake' => 'bg-info-subtle text-info-emphasis', 'adjustment' => 'bg-secondary-subtle text-secondary-emphasis'];
@endphp
<nav aria-label="breadcrumb">
    <ol class="breadcrumb mb-3">
        <li class="breadcrumb-item"><a href="{{ route('admin.dashboard') }}">Quản trị</a></li>
        <li class="breadcrumb-item active" aria-current="page">Kho & công thức</li>
    </ol>
</nav>
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3 mb-4">
    <div>
        <h1 class="h3 mb-0">Kho & công thức món</h1>
        <p class="text-muted mb-0">Xác nhận món sẽ <strong>giữ chỗ</strong> nguyên liệu; khi bắt đầu pha mới <strong>trừ kho</strong> theo giá vốn bình quân. Hủy món chưa pha sẽ trả lại phần đang giữ.</p>
    </div>
    <a class="btn btn-outline-secondary" href="{{ route('admin.dashboard') }}"><i class="bi bi-arrow-left me-1"></i> Về quản trị</a>
</div>

{{-- Nguyên liệu --}}
<section class="mb-4">
    <div class="card mb-3">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h2 class="h5 mb-0"><i class="bi bi-basket me-2"></i>Nguyên liệu</h2>
            <span class="badge text-bg-light border">{{ $ingredients->count() }} nguyên liệu · giá trị tồn {{ $money($ingredients->sum(fn ($i) => $i->stock_milli / 1000 * $i->avg_cost)) }}</span>
        </div>
        <div class="card-body">
            <form method="post" action="{{ route('admin.ingredients.add') }}" class="row g-2 align-items-end">@csrf
                <div class="col-md-3"><label class="form-label" for="ingredient-name">Tên nguyên liệu</label><input class="form-control" id="ingredient-name" name="name" maxlength="100" required placeholder="Ví dụ: Sữa tươi"></div>
                <div class="col-md-2"><label class="form-label" for="ingredient-unit">Đơn vị dùng</label><input class="form-control" id="ingredient-unit" name="unit" maxlength="20" required placeholder="g, ml, quả"></div>
                <div class="col-md-2"><label class="form-label" for="ingredient-low">Cảnh báo dưới</label><input class="form-control" id="ingredient-low" name="low_stock" type="number" min="0" max="100000" step="0.001" value="0" required></div>
                <div class="col-md-2"><label class="form-label" for="ingredient-purchase-unit">Đơn vị nhập <small class="text-muted">(tuỳ chọn)</small></label><input class="form-control" id="ingredient-purchase-unit" name="purchase_unit" maxlength="20" placeholder="hộp, bao"></div>
                <div class="col-md-1"><label class="form-label" for="ingredient-factor">= ? đv dùng</label><input class="form-control" id="ingredient-factor" name="purchase_factor" type="number" min="0.001" step="0.001" placeholder="1000"></div>
                <div class="col-md-2 d-grid"><button class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i> Thêm</button></div>
                <div class="col-12 form-text">Ví dụ: đơn vị dùng <strong>ml</strong>, đơn vị nhập <strong>hộp</strong>, 1 hộp = <strong>1000</strong> ml. Khi nhập hàng có thể nhập theo hộp.</div>
            </form>
        </div>
    </div>
    @if($ingredients->isEmpty())
        <div class="empty-state"><i class="bi bi-basket"></i><strong>Chưa có nguyên liệu</strong><span>Hãy thêm nguyên liệu, nhập hàng rồi gắn công thức cho món.</span></div>
    @else
    <div class="card">
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr><th class="ps-3">Nguyên liệu</th><th class="text-end">Tồn kho</th><th class="text-end">Đang giữ</th><th class="text-end">Dùng được</th><th class="text-end">Giá vốn BQ</th><th class="text-end">Giá trị tồn</th><th class="pe-3 text-end">Thao tác</th></tr></thead>
                <tbody>
                @foreach($ingredients as $ingredient)
                @php
                    $available = $ingredient->stock_milli - $ingredient->reserved_milli;
                    $isLowStock = $available <= $ingredient->low_stock_milli;
                @endphp
                <tr class="{{ $isLowStock ? 'table-danger' : '' }}">
                    <td class="ps-3">
                        <strong>{{ $ingredient->name }}</strong>
                        @if($isLowStock)<span class="badge bg-danger-subtle text-danger-emphasis ms-1">Sắp hết</span>@endif
                        <div class="small text-muted">Đơn vị: {{ $ingredient->unit }}@if($ingredient->purchase_unit) · 1 {{ $ingredient->purchase_unit }} = {{ rtrim(rtrim(number_format((float) $ingredient->purchase_factor, 3, ',', '.'), '0'), ',') }} {{ $ingredient->unit }}@endif · cảnh báo dưới {{ $qty($ingredient->low_stock_milli) }}</div>
                    </td>
                    <td class="text-end text-nowrap">{{ $qty($ingredient->stock_milli) }} {{ $ingredient->unit }}</td>
                    <td class="text-end text-nowrap text-muted">{{ $qty($ingredient->reserved_milli) }}</td>
                    <td class="text-end text-nowrap fw-semibold">{{ $qty($available) }}</td>
                    <td class="text-end text-nowrap">{{ number_format((float) $ingredient->avg_cost, 2, ',', '.') }} ₫/{{ $ingredient->unit }}</td>
                    <td class="text-end text-nowrap">{{ $money($ingredient->stock_milli / 1000 * $ingredient->avg_cost) }}</td>
                    <td class="pe-3 text-end"><button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="collapse" data-bs-target="#stock-{{ $ingredient->id }}" aria-expanded="false" aria-controls="stock-{{ $ingredient->id }}">Nhập / xuất</button></td>
                </tr>
                <tr class="collapse" id="stock-{{ $ingredient->id }}">
                    <td colspan="7" class="bg-body-tertiary px-3">
                        <div class="row g-3 py-2">
                            <div class="col-lg-3">
                                <form method="post" action="{{ route('admin.ingredients.purchase', $ingredient->id) }}" class="card card-body h-100">@csrf
                                    <h3 class="h6"><i class="bi bi-truck me-1"></i>Nhập hàng</h3>
                                    <div class="input-group input-group-sm mb-2">
                                        <input class="form-control" name="quantity" type="number" min="0.001" step="0.001" required placeholder="Số lượng" aria-label="Số lượng nhập">
                                        <select class="form-select" name="unit_choice" aria-label="Đơn vị nhập" style="max-width: 7rem">
                                            <option value="base">{{ $ingredient->unit }}</option>
                                            @if($ingredient->purchase_unit)<option value="purchase" selected>{{ $ingredient->purchase_unit }}</option>@endif
                                        </select>
                                    </div>
                                    <input class="form-control form-control-sm mb-2" name="total_cost" type="number" min="0" required placeholder="Tổng tiền nhập (₫)" aria-label="Tổng tiền nhập">
                                    <input class="form-control form-control-sm mb-2" name="note" maxlength="150" placeholder="Nhà cung cấp / ghi chú" aria-label="Ghi chú nhập hàng">
                                    <button class="btn btn-sm btn-success mt-auto">Ghi nhập hàng</button>
                                </form>
                            </div>
                            <div class="col-lg-3">
                                <form method="post" action="{{ route('admin.ingredients.adjust', $ingredient->id) }}" class="card card-body h-100">@csrf
                                    <input type="hidden" name="type" value="waste">
                                    <h3 class="h6"><i class="bi bi-trash3 me-1"></i>Hao hụt / hủy</h3>
                                    <input class="form-control form-control-sm mb-2" name="quantity" type="number" min="0.001" step="0.001" required placeholder="Số lượng ({{ $ingredient->unit }})" aria-label="Số lượng hao hụt">
                                    <input class="form-control form-control-sm mb-2" name="reason" maxlength="200" required placeholder="Lý do: hết hạn, làm đổ…" aria-label="Lý do hao hụt">
                                    <button class="btn btn-sm btn-outline-danger mt-auto">Ghi hao hụt</button>
                                </form>
                            </div>
                            <div class="col-lg-3">
                                <form method="post" action="{{ route('admin.ingredients.adjust', $ingredient->id) }}" class="card card-body h-100">@csrf
                                    <input type="hidden" name="type" value="stocktake">
                                    <h3 class="h6"><i class="bi bi-clipboard-check me-1"></i>Kiểm kê</h3>
                                    <input class="form-control form-control-sm mb-2" name="quantity" type="number" min="0" step="0.001" required placeholder="Số đếm thực tế ({{ $ingredient->unit }})" aria-label="Số đếm thực tế">
                                    <input class="form-control form-control-sm mb-2" name="reason" maxlength="200" placeholder="Ghi chú (tuỳ chọn)" aria-label="Ghi chú kiểm kê">
                                    <button class="btn btn-sm btn-outline-info mt-auto">Lưu kiểm kê</button>
                                </form>
                            </div>
                            <div class="col-lg-3">
                                <form method="post" action="{{ route('admin.ingredients.update', $ingredient->id) }}" class="card card-body h-100">@csrf
                                    <h3 class="h6"><i class="bi bi-gear me-1"></i>Cài đặt</h3>
                                    <label class="form-label small mb-1" for="low-{{ $ingredient->id }}">Cảnh báo dưới ({{ $ingredient->unit }})</label>
                                    <input class="form-control form-control-sm mb-2" id="low-{{ $ingredient->id }}" name="low_stock" type="number" min="0" step="0.001" value="{{ $ingredient->low_stock_milli / 1000 }}" required>
                                    <div class="input-group input-group-sm mb-2">
                                        <span class="input-group-text">1</span>
                                        <input class="form-control" name="purchase_unit" maxlength="20" value="{{ $ingredient->purchase_unit }}" placeholder="hộp" aria-label="Đơn vị nhập">
                                        <span class="input-group-text">=</span>
                                        <input class="form-control" name="purchase_factor" type="number" min="0.001" step="0.001" value="{{ $ingredient->purchase_factor ? (float) $ingredient->purchase_factor : '' }}" placeholder="1000" aria-label="Quy đổi">
                                        <span class="input-group-text">{{ $ingredient->unit }}</span>
                                    </div>
                                    <button class="btn btn-sm btn-outline-secondary mt-auto">Lưu cài đặt</button>
                                </form>
                            </div>
                        </div>
                    </td>
                </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>
    @endif
</section>

{{-- Công thức --}}
<section class="mb-4">
    <div class="row g-3 mb-3">
        <div class="col-xl-7">
            <div class="card h-100">
                <div class="card-header"><h2 class="h5 mb-0"><i class="bi bi-journal-check me-2"></i>Công thức món</h2></div>
                <div class="card-body">
                    <p class="text-muted small">Chọn “Mọi size” cho định lượng chung. Chọn một size để ghi đè riêng nguyên liệu đó cho size ấy (ví dụ size L dùng 30 g thay vì 20 g). Nhập 0 để xoá dòng.</p>
                    <form method="post" action="{{ route('admin.recipes.set') }}" class="row g-2 align-items-end">@csrf
                        <div class="col-md-4"><label class="form-label" for="recipe-product">Món</label><select class="form-select" id="recipe-product" name="product_id" required>@foreach($products as $product)<option value="{{ $product->id }}">{{ $product->is_demo ? '[Mẫu] ' : '' }}{{ $product->name }}</option>@endforeach</select></div>
                        <div class="col-md-2"><label class="form-label" for="recipe-size">Size</label><select class="form-select" id="recipe-size" name="product_size_id"><option value="">Mọi size</option>@foreach($sizes as $size)<option value="{{ $size->id }}" data-product="{{ $size->product_id }}">{{ $size->name }}</option>@endforeach</select></div>
                        <div class="col-md-3"><label class="form-label" for="recipe-ingredient">Nguyên liệu</label><select class="form-select" id="recipe-ingredient" name="ingredient_id" required>@foreach($ingredients as $ingredient)<option value="{{ $ingredient->id }}">{{ $ingredient->name }} ({{ $ingredient->unit }})</option>@endforeach</select></div>
                        <div class="col-md-1"><label class="form-label" for="recipe-quantity">Lượng</label><input class="form-control" id="recipe-quantity" name="quantity" type="number" min="0" max="100000" step="0.001" required></div>
                        <div class="col-md-2 d-grid"><button class="btn btn-primary" @disabled($products->isEmpty() || $ingredients->isEmpty())>Lưu</button></div>
                    </form>
                </div>
            </div>
        </div>
        <div class="col-xl-5">
            <div class="card h-100">
                <div class="card-header"><h2 class="h5 mb-0"><i class="bi bi-plus-circle me-2"></i>Định lượng topping</h2></div>
                <div class="card-body">
                    <p class="text-muted small">Nguyên liệu thêm vào mỗi ly khi khách chọn topping này.</p>
                    <form method="post" action="{{ route('admin.topping-recipes.set') }}" class="row g-2 align-items-end">@csrf
                        <div class="col-md-5"><label class="form-label" for="topping-select">Topping</label><select class="form-select" id="topping-select" name="product_topping_id" required>@foreach($toppings as $topping)<option value="{{ $topping->id }}">{{ $topping->name }} · {{ $products->firstWhere('id', $topping->product_id)?->name }}</option>@endforeach</select></div>
                        <div class="col-md-4"><label class="form-label" for="topping-ingredient">Nguyên liệu</label><select class="form-select" id="topping-ingredient" name="ingredient_id" required>@foreach($ingredients as $ingredient)<option value="{{ $ingredient->id }}">{{ $ingredient->name }} ({{ $ingredient->unit }})</option>@endforeach</select></div>
                        <div class="col-md-3"><label class="form-label" for="topping-quantity">Lượng</label><input class="form-control" id="topping-quantity" name="quantity" type="number" min="0" step="0.001" required></div>
                        <div class="col-12 d-grid"><button class="btn btn-outline-primary" @disabled($toppings->isEmpty() || $ingredients->isEmpty())>Lưu định lượng topping</button></div>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <div class="row g-3">
        @foreach($products as $product) @if(isset($recipes[$product->id]) || isset($toppingRecipes[$product->id]))
        <div class="col-md-6 col-xl-4">
            <div class="card h-100">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start mb-2">
                        <h3 class="h6 mb-0">{{ $product->name }}</h3>
                        @if($product->is_demo)<span class="badge bg-warning-subtle text-warning-emphasis">Mẫu</span>@endif
                    </div>
                    <ul class="list-group list-group-flush small">
                        @foreach($recipes[$product->id] ?? [] as $recipe)
                        <li class="list-group-item px-0 d-flex justify-content-between"><span>{{ $recipe->ingredient_name }} @if($recipe->size_name)<span class="badge text-bg-light border">Size {{ $recipe->size_name }}</span>@endif</span><span class="text-muted">{{ $qty($recipe->quantity_milli) }} {{ $recipe->unit }}</span></li>
                        @endforeach
                        @foreach($toppingRecipes[$product->id] ?? [] as $recipe)
                        <li class="list-group-item px-0 d-flex justify-content-between"><span>+ {{ $recipe->topping_name }}: {{ $recipe->ingredient_name }}</span><span class="text-muted">{{ $qty($recipe->quantity_milli) }} {{ $recipe->unit }}</span></li>
                        @endforeach
                    </ul>
                    <div class="mt-2 pt-2 border-top small">
                        @foreach($costs[$product->id] as $cost)
                        <div class="d-flex justify-content-between">
                            <span class="text-muted">Giá vốn{{ $cost['label'] ? ' size '.$cost['label'] : '' }}</span>
                            <span>~{{ $money($cost['cost']) }} @if($cost['price'] > 0)<span class="text-success">· lãi gộp {{ round(($cost['price'] - $cost['cost']) / $cost['price'] * 100) }}%</span>@endif</span>
                        </div>
                        @endforeach
                    </div>
                </div>
            </div>
        </div>
        @endif @endforeach
    </div>
</section>

{{-- Biến động --}}
<section class="card">
    <div class="card-header"><h2 class="h5 mb-0"><i class="bi bi-clock-history me-2"></i>Biến động gần đây</h2></div>
    @if($movements->isEmpty())
        <div class="card-body"><p class="text-muted mb-0">Chưa có biến động kho.</p></div>
    @else
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th class="ps-3">Thời gian</th><th>Loại</th><th>Nguyên liệu</th><th class="text-end">Thay đổi</th><th class="text-end">Đơn giá</th><th>Nội dung</th><th class="pe-3">Người ghi</th></tr></thead>
            <tbody>
            @foreach($movements as $movement)
                <tr>
                    <td class="ps-3 text-nowrap">{{ \Carbon\Carbon::parse($movement->created_at)->format('d/m H:i') }}</td>
                    <td><span class="badge {{ $movementBadges[$movement->type] ?? 'bg-secondary-subtle' }}">{{ \App\Support\Stock::MOVEMENT_LABELS[$movement->type] ?? $movement->type }}</span></td>
                    <td>{{ $movement->ingredient_name }}</td>
                    <td class="text-end text-nowrap {{ $movement->change_milli > 0 ? 'text-success' : ($movement->change_milli < 0 ? 'text-danger' : '') }}">{{ $movement->change_milli > 0 ? '+' : '' }}{{ $qty($movement->change_milli) }} {{ $movement->unit }}</td>
                    <td class="text-end text-nowrap text-muted">{{ $movement->unit_cost !== null ? number_format((float) $movement->unit_cost, 2, ',', '.').' ₫' : '—' }}</td>
                    <td>{{ $movement->reason }}</td>
                    <td class="pe-3 text-muted">{{ $movement->user_name ?? 'Hệ thống' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    @endif
</section>
<script>
(() => {
    const product = document.getElementById('recipe-product');
    const size = document.getElementById('recipe-size');
    if (! product || ! size) { return; }
    const filter = () => {
        [...size.options].forEach((option) => { if (option.value) { option.hidden = option.dataset.product !== product.value; } });
        if (size.selectedOptions[0]?.hidden) { size.value = ''; }
    };
    product.addEventListener('change', filter);
    filter();
})();
</script>
@endsection
