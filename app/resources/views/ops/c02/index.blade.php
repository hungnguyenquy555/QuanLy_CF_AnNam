@extends('layouts.metis')
@section('title', 'Nguyên vật liệu · '.$shop['shop_name'])
@section('topbar', 'Quản lý nguyên vật liệu')
@section('content')
@php
    use App\Domains\Operations\Services\C02_Ingredient\IngredientUnitService;
    use App\Domains\Shared\MoneyService;
    use App\Domains\Shared\RbacService;

    $canManage = RbacService::allowed('inventory.manage');
    $canViewCost = $canViewCost ?? RbacService::allowed('inventory.cost_view');
    $qty = fn (int $milli): string => IngredientUnitService::format($milli);
@endphp

<x-page-header title="Quản lý nguyên vật liệu" subtitle="Danh mục nhóm, đơn vị quy đổi, tồn đầu kỳ, giá vốn bình quân di động, lô hạn sử dụng, bao bì và bán thành phẩm.">
    @if($canManage)
        <button class="btn btn-primary" type="button" data-bs-toggle="collapse" data-bs-target="#c02-add-ingredient" aria-expanded="false" aria-controls="c02-add-ingredient">
            <i class="bi bi-plus-lg me-1"></i> Thêm nguyên liệu
        </button>
    @endif
</x-page-header>

<div class="stat-strip">
    <div class="stat">
        <span class="stat-label">Tổng nguyên liệu</span>
        <span class="stat-value">{{ $summary['total'] }}</span>
        <span class="stat-note">{{ $summary['active'] }} đang sử dụng</span>
    </div>
    <div class="stat {{ $summary['low_stock'] > 0 ? 'is-alert' : '' }}">
        <span class="stat-label">Dưới tối thiểu</span>
        <span class="stat-value">{{ $summary['low_stock'] }}</span>
        <span class="stat-note">cần nhập bổ sung</span>
    </div>
    <div class="stat">
        <span class="stat-label">Vượt tối đa</span>
        <span class="stat-value">{{ $summary['over_max'] }}</span>
        <span class="stat-note">ngưỡng chống nhập dư</span>
    </div>
    <div class="stat {{ $summary['expiring_or_expired'] > 0 ? 'is-alert' : '' }}">
        <span class="stat-label">Hạn sử dụng</span>
        <span class="stat-value">{{ $summary['expiring_or_expired'] }}</span>
        <span class="stat-note">lô hết hạn / sắp hết hạn</span>
    </div>
    @if($canViewCost)
        <div class="stat">
            <span class="stat-label">Giá trị tồn kho</span>
            <span class="stat-value">{{ MoneyService::formatVnd((int) $summary['total_value_vnd']) }}</span>
            <span class="stat-note">theo giá vốn bình quân</span>
        </div>
    @endif
</div>

<ul class="nav page-tabs" role="tablist" id="c02-tabs">
    <li class="nav-item" role="presentation">
        <button class="nav-link active" id="tab-c02-list" data-bs-toggle="tab" data-bs-target="#pane-c02-list" type="button" role="tab" aria-controls="pane-c02-list" aria-selected="true">
            <i class="bi bi-basket me-1"></i>Nguyên vật liệu ({{ $ingredients->count() }})
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link" id="tab-c02-categories" data-bs-toggle="tab" data-bs-target="#pane-c02-categories" type="button" role="tab" aria-controls="pane-c02-categories" aria-selected="false">
            <i class="bi bi-tags me-1"></i>Danh mục nhóm ({{ $categories->count() }})
        </button>
    </li>
</ul>

<div class="tab-content">
    <section class="tab-pane fade show active" id="pane-c02-list" role="tabpanel" aria-labelledby="tab-c02-list" tabindex="0">
        @if($canManage)
            <div class="collapse mb-3" id="c02-add-ingredient">
                <div class="card">
                    <div class="card-header"><h2 class="h6 mb-0">Thêm nguyên liệu mới</h2></div>
                    <div class="card-body">
                        <form method="post" action="{{ route('c02.ingredients.store') }}" enctype="multipart/form-data" class="row g-2 align-items-end">
                            @csrf
                            <div class="col-md-2">
                                <label class="form-label" for="c02-code">Mã nguyên liệu</label>
                                <input class="form-control" id="c02-code" name="code" maxlength="30" placeholder="Để trống tự sinh">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label" for="c02-name">Tên nguyên liệu *</label>
                                <input class="form-control" id="c02-name" name="name" maxlength="100" required placeholder="Ví dụ: Cà phê Arabica">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label" for="c02-category">Danh mục</label>
                                <input class="form-control" id="c02-category" name="category" list="c02-category-options" maxlength="60" placeholder="Cà phê, Sữa...">
                                <datalist id="c02-category-options">
                                    @foreach($categories as $cat)
                                        <option value="{{ $cat['name'] }}">
                                    @endforeach
                                </datalist>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label" for="c02-unit">Đơn vị cơ sở *</label>
                                <input class="form-control" id="c02-unit" name="unit" list="c02-unit-options" maxlength="20" required placeholder="g, ml, cái">
                                <datalist id="c02-unit-options">
                                    @foreach(IngredientUnitService::RECOMMENDED_BASE_UNITS as $u)
                                        <option value="{{ $u }}">
                                    @endforeach
                                </datalist>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label" for="c02-image">Hình ảnh nhận diện</label>
                                <input class="form-control" id="c02-image" name="image" type="file" accept="image/jpeg,image/png,image/webp">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label" for="c02-purchase-unit">Đơn vị mua</label>
                                <input class="form-control" id="c02-purchase-unit" name="purchase_unit" maxlength="20" placeholder="kg, hộp, thùng">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label" for="c02-purchase-factor">Hệ số quy đổi</label>
                                <input class="form-control" id="c02-purchase-factor" name="purchase_factor" type="number" min="0.001" step="0.001" placeholder="1000">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label" for="c02-low">Tồn tối thiểu</label>
                                <input class="form-control" id="c02-low" name="low_stock" type="number" min="0" step="0.001" value="0">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label" for="c02-max">Tồn tối đa</label>
                                <input class="form-control" id="c02-max" name="max_stock" type="number" min="0" step="0.001" placeholder="Không giới hạn">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label" for="c02-shelf-life">Hạn dùng chuẩn (ngày)</label>
                                <input class="form-control" id="c02-shelf-life" name="shelf_life_days" type="number" min="1" max="3650" placeholder="Không có hạn">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label" for="c02-location">Vị trí lưu trữ</label>
                                <input class="form-control" id="c02-location" name="storage_location" maxlength="80" placeholder="Kho chính / Kệ A1">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="c02-condition">Điều kiện bảo quản</label>
                                <input class="form-control" id="c02-condition" name="storage_condition" maxlength="160" placeholder="Khô ráo < 25°C hoặc mát 2-5°C">
                            </div>
                            <div class="col-md-4 d-flex align-items-center gap-3 pt-3">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" id="c02-is-packaging" name="is_packaging" value="1">
                                    <label class="form-check-label" for="c02-is-packaging">Bao bì / vật tư tiêu hao</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" id="c02-is-semi" name="is_semi_finished" value="1">
                                    <label class="form-check-label" for="c02-is-semi">Sơ chế / bán thành phẩm</label>
                                </div>
                            </div>
                            <div class="col-md-4 d-grid">
                                <button class="btn btn-primary" type="submit"><i class="bi bi-check2-circle me-1"></i> Lưu nguyên liệu</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        @endif

        <div class="card mb-3">
            <div class="card-body">
                <form method="get" action="{{ route('c02.index') }}" class="row g-2 align-items-end">
                    <div class="col-md-3">
                        <label class="form-label small mb-1" for="filter-q">Tìm theo mã, tên, vị trí</label>
                        <input class="form-control form-control-sm" id="filter-q" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Ví dụ: NL-00001, Cà phê, Kệ A">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small mb-1" for="filter-category">Nhóm nguyên liệu</label>
                        <select class="form-select form-select-sm" id="filter-category" name="category">
                            <option value="">Tất cả nhóm</option>
                            @foreach($categories as $cat)
                                <option value="{{ $cat['name'] }}" @selected(($filters['category'] ?? '') === $cat['name'])>{{ $cat['name'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small mb-1" for="filter-warehouse">Kho lưu trữ</label>
                        <select class="form-select form-select-sm" id="filter-warehouse" name="warehouse_id">
                            <option value="">Tất cả kho</option>
                            @foreach($warehouses as $w)
                                <option value="{{ $w->id }}" @selected((string) ($filters['warehouse_id'] ?? '') === (string) $w->id)>{{ $w->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-1">
                        <label class="form-label small mb-1" for="filter-status">Trạng thái</label>
                        <select class="form-select form-select-sm" id="filter-status" name="status">
                            <option value="all" @selected(($filters['status'] ?? 'all') === 'all')>Tất cả</option>
                            <option value="active" @selected(($filters['status'] ?? '') === 'active')>Đang dùng</option>
                            <option value="inactive" @selected(($filters['status'] ?? '') === 'inactive')>Ngừng dùng</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small mb-1" for="filter-stock">Ngưỡng tồn</label>
                        <select class="form-select form-select-sm" id="filter-stock" name="stock_state">
                            <option value="">Tất cả ngưỡng</option>
                            <option value="low" @selected(($filters['stock_state'] ?? '') === 'low')>Dưới tối thiểu</option>
                            <option value="over_max" @selected(($filters['stock_state'] ?? '') === 'over_max')>Vượt tối đa</option>
                            <option value="out" @selected(($filters['stock_state'] ?? '') === 'out')>Hết tồn khả dụng</option>
                            <option value="normal" @selected(($filters['stock_state'] ?? '') === 'normal')>Bình thường</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small mb-1" for="filter-expiry">Hạn & loại</label>
                        <div class="input-group input-group-sm">
                            <select class="form-select" id="filter-expiry" name="expiry" aria-label="Lọc theo hạn sử dụng">
                                <option value="">Mọi hạn</option>
                                <option value="expired" @selected(($filters['expiry'] ?? '') === 'expired')>Đã hết hạn</option>
                                <option value="expiring_soon" @selected(($filters['expiry'] ?? '') === 'expiring_soon')>Sắp hết hạn</option>
                                <option value="no_expiry" @selected(($filters['expiry'] ?? '') === 'no_expiry')>Không hạn</option>
                            </select>
                            <select class="form-select" name="type" aria-label="Lọc theo loại">
                                <option value="">Mọi loại</option>
                                <option value="raw" @selected(($filters['type'] ?? '') === 'raw')>Thô</option>
                                <option value="packaging" @selected(($filters['type'] ?? '') === 'packaging')>Bao bì</option>
                                <option value="semi_finished" @selected(($filters['type'] ?? '') === 'semi_finished')>Bán TP</option>
                            </select>
                        </div>
                    </div>
                    <div class="col-12 d-flex justify-content-end gap-2">
                        <a class="btn btn-sm btn-outline-secondary" href="{{ route('c02.index') }}">Xóa bộ lọc</a>
                        <button class="btn btn-sm btn-primary" type="submit"><i class="bi bi-funnel me-1"></i>Lọc nguyên liệu</button>
                    </div>
                </form>
            </div>
        </div>

        @if($ingredients->isEmpty())
            <div class="empty-state">
                <i class="bi bi-basket"></i>
                <strong>Chưa có dữ liệu</strong>
                <span>Không tìm thấy nguyên liệu phù hợp. Hãy thêm nguyên liệu mới hoặc nới lỏng bộ lọc.</span>
            </div>
        @else
            <div class="card">
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead>
                            <tr>
                                <th class="ps-3">Mã / Nguyên liệu</th>
                                <th>Nhóm & phân loại</th>
                                <th class="text-end">Tồn / Khả dụng</th>
                                <th class="text-end">Min / Max</th>
                                @if($canViewCost)
                                    <th class="text-end">Giá vốn BQ</th>
                                    <th class="text-end">Giá trị tồn</th>
                                @endif
                                <th>Lưu trữ & Hạn</th>
                                <th class="pe-3 text-end">Thao tác</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($ingredients as $ing)
                                <tr class="{{ $ing->is_low_stock ? 'row-alert' : '' }} {{ ! $ing->active ? 'opacity-75' : '' }}">
                                    <td class="ps-3">
                                        <div class="d-flex align-items-center gap-2">
                                            @if($ing->image_path)
                                                <img src="{{ asset($ing->image_path) }}" alt="{{ $ing->name }}" class="rounded border object-fit-cover" width="40" height="40">
                                            @else
                                                <div class="rounded border bg-body-tertiary d-flex align-items-center justify-content-center text-muted" style="width:40px;height:40px"><i class="bi bi-box"></i></div>
                                            @endif
                                            <div>
                                                <a class="fw-semibold text-decoration-none" href="{{ route('c02.ingredients.show', $ing->id) }}">{{ $ing->name }}</a>
                                                <div class="small text-muted">
                                                    <code>{{ $ing->code ?: 'CHƯA-CÓ-MÃ' }}</code>
                                                    · ĐV: {{ $ing->unit }}
                                                    @if($ing->purchase_unit)
                                                        · 1 {{ $ing->purchase_unit }} = {{ IngredientUnitService::formatDecimal($ing->purchase_factor, 3) }} {{ $ing->unit }}
                                                    @endif
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <div>{{ $ing->category ?: 'Chưa phân nhóm' }}</div>
                                        <div class="d-flex flex-wrap gap-1 mt-1">
                                            @if(! $ing->active)<span class="badge bg-secondary">Ngừng dùng</span>@endif
                                            @if($ing->is_packaging)<span class="badge bg-info-subtle text-info-emphasis">Bao bì</span>@endif
                                            @if($ing->is_semi_finished)<span class="badge bg-warning-subtle text-warning-emphasis">Bán thành phẩm</span>@endif
                                            @if($ing->is_low_stock)<span class="badge bg-danger-subtle text-danger-emphasis">Sắp hết</span>@endif
                                            @if($ing->is_over_max)<span class="badge bg-warning text-dark">Vượt tối đa</span>@endif
                                        </div>
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <div class="fw-semibold">{{ $qty($ing->display_stock_milli) }} {{ $ing->unit }}</div>
                                        <div class="small text-muted">Khả dụng: {{ $qty($ing->available_milli) }} {{ $ing->unit }}</div>
                                    </td>
                                    <td class="text-end text-nowrap small">
                                        <div>Min: {{ $qty($ing->effective_low_milli) }}</div>
                                        <div class="text-muted">Max: {{ $ing->effective_max_milli !== null ? $qty($ing->effective_max_milli) : '—' }}</div>
                                    </td>
                                    @if($canViewCost)
                                        <td class="text-end text-nowrap">
                                            {{ IngredientUnitService::formatDecimal($ing->avg_cost) }} ₫/{{ $ing->unit }}
                                        </td>
                                        <td class="text-end text-nowrap fw-semibold">
                                            {{ MoneyService::formatVnd((int) $ing->stock_value_vnd) }}
                                        </td>
                                    @endif
                                    <td class="small">
                                        <div>{{ $ing->storage_location ?: 'Chưa gán vị trí' }}</div>
                                        @if($ing->storage_condition)
                                            <div class="text-muted">{{ $ing->storage_condition }}</div>
                                        @endif
                                        @if($ing->expired_milli > 0)
                                            <span class="badge bg-danger">Có lô hết hạn</span>
                                        @elseif($ing->expiring_soon_milli > 0)
                                            <span class="badge bg-warning text-dark">Sắp hết hạn ({{ $ing->nearest_expiry }})</span>
                                        @elseif($ing->nearest_expiry)
                                            <span class="text-muted">HSD gần nhất: {{ $ing->nearest_expiry }}</span>
                                        @else
                                            <span class="text-muted">Không có hạn</span>
                                        @endif
                                    </td>
                                    <td class="pe-3 text-end text-nowrap">
                                        <a class="btn btn-sm btn-outline-primary" href="{{ route('c02.ingredients.show', $ing->id) }}">Chi tiết</a>
                                        @if($canManage)
                                            <form class="d-inline" method="post" action="{{ route('c02.ingredients.toggle', $ing->id) }}">
                                                @csrf
                                                <button class="btn btn-sm {{ $ing->active ? 'btn-outline-secondary' : 'btn-outline-success' }}" type="submit">
                                                    {{ $ing->active ? 'Ngừng dùng' : 'Kích hoạt' }}
                                                </button>
                                            </form>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </section>

    <section class="tab-pane fade" id="pane-c02-categories" role="tabpanel" aria-labelledby="tab-c02-categories" tabindex="0">
        @if($canManage)
            <div class="card mb-3">
                <div class="card-header"><h2 class="h6 mb-0">Tạo danh mục nguyên liệu</h2></div>
                <div class="card-body">
                    <form method="post" action="{{ route('c02.categories.store') }}" class="row g-2 align-items-end">
                        @csrf
                        <div class="col-md-2">
                            <label class="form-label" for="cat-code">Mã nhóm *</label>
                            <input class="form-control" id="cat-code" name="code" maxlength="30" required placeholder="CAPHE">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="cat-name">Tên nhóm *</label>
                            <input class="form-control" id="cat-name" name="name" maxlength="60" required placeholder="Cà phê">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="cat-desc">Mô tả</label>
                            <input class="form-control" id="cat-desc" name="description" maxlength="200" placeholder="Hạt rang xay, cà phê hòa tan...">
                        </div>
                        <div class="col-md-2 d-grid">
                            <button class="btn btn-primary" type="submit">Tạo danh mục</button>
                        </div>
                    </form>
                </div>
            </div>
        @endif

        @if($categories->isEmpty())
            <div class="empty-state">
                <i class="bi bi-tags"></i>
                <strong>Chưa có dữ liệu</strong>
                <span>Chưa có danh mục nguyên liệu nào.</span>
            </div>
        @else
            <div class="card">
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead>
                            <tr>
                                <th class="ps-3">Mã nhóm</th>
                                <th>Tên nhóm</th>
                                <th>Mô tả</th>
                                <th class="text-end">Số nguyên liệu</th>
                                <th class="pe-3 text-end">Thao tác</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($categories as $cat)
                                <tr>
                                    <td class="ps-3"><code>{{ $cat['code'] }}</code></td>
                                    <td class="fw-semibold">{{ $cat['name'] }}</td>
                                    <td class="text-muted">{{ $cat['description'] ?: '—' }}</td>
                                    <td class="text-end">{{ $cat['ingredient_count'] }}</td>
                                    <td class="pe-3 text-end">
                                        @if($canManage && $cat['managed'])
                                            <form class="d-inline" method="post" action="{{ route('c02.categories.destroy', $cat['code']) }}">
                                                @csrf
                                                @method('DELETE')
                                                <button class="btn btn-sm btn-outline-danger" type="submit" @disabled($cat['ingredient_count'] > 0)>Xóa</button>
                                            </form>
                                        @else
                                            <span class="small text-muted">—</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </section>
</div>
@endsection
