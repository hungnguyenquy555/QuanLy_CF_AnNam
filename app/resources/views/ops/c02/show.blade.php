@extends('layouts.metis')
@section('title', $ingredient->name.' · Nguyên vật liệu · '.$shop['shop_name'])
@section('topbar', 'Chi tiết nguyên liệu')
@section('content')
@php
    use App\Domains\Operations\Services\C02_Ingredient\IngredientUnitService;
    use App\Domains\Shared\MoneyService;
    use App\Domains\Shared\RbacService;
    use Illuminate\Support\Str;

    $canManage = RbacService::allowed('inventory.manage');
    $canViewCost = $canViewCost ?? RbacService::allowed('inventory.cost_view');
    $qty = fn (int $milli): string => IngredientUnitService::format($milli);
    $availableMilli = (int) $ingredient->stock_milli - (int) $ingredient->reserved_milli;
    $today = now()->toDateString();
    $soonDate = now()->addDays(7)->toDateString();
    $stockValueVnd = $canViewCost
        ? (int) bcadd(bcmul(IngredientUnitService::toDecimal((int) $ingredient->stock_milli), (string) ($ingredient->avg_cost ?? '0'), 4), '0.5', 0)
        : null;
@endphp

<x-page-header :title="$ingredient->name" :subtitle="'Mã: '.($ingredient->code ?: 'Chưa có').' · Đơn vị cơ sở: '.$ingredient->unit.($ingredient->purchase_unit ? ' · Đơn vị mua: 1 '.$ingredient->purchase_unit.' = '.IngredientUnitService::formatDecimal($ingredient->purchase_factor, 3).' '.$ingredient->unit : '')">
    <a class="btn btn-outline-secondary" href="{{ route('c02.index') }}"><i class="bi bi-arrow-left me-1"></i> Danh sách</a>
    @if($canManage)
        <form class="d-inline" method="post" action="{{ route('c02.ingredients.toggle', $ingredient->id) }}">
            @csrf
            <button class="btn {{ $ingredient->active ? 'btn-outline-warning' : 'btn-success' }}" type="submit">
                {{ $ingredient->active ? 'Ngừng sử dụng' : 'Kích hoạt lại' }}
            </button>
        </form>
    @endif
</x-page-header>

@if(! $ingredient->active)
    <div class="alert alert-secondary">
        <i class="bi bi-pause-circle me-2"></i>Nguyên liệu đang <strong>ngừng sử dụng</strong> (ẩn khỏi công thức mới, vẫn giữ nguyên toàn bộ lịch sử kho và công thức cũ).
    </div>
@endif

@if($dependentRecipes !== [])
    <div class="alert alert-info">
        <strong><i class="bi bi-diagram-3 me-2"></i>Công thức đang sử dụng nguyên liệu này ({{ count($dependentRecipes) }}):</strong>
        <span>{{ collect($dependentRecipes)->pluck('label')->implode(', ') }}</span>
    </div>
@endif

<div class="stat-strip">
    <div class="stat">
        <span class="stat-label">Tồn kho thực tế</span>
        <span class="stat-value">{{ $qty((int) $ingredient->stock_milli) }} {{ $ingredient->unit }}</span>
        <span class="stat-note">Đang giữ chỗ: {{ $qty((int) $ingredient->reserved_milli) }} {{ $ingredient->unit }}</span>
    </div>
    <div class="stat {{ $availableMilli <= $ingredient->low_stock_milli ? 'is-alert' : '' }}">
        <span class="stat-label">Khả dụng</span>
        <span class="stat-value">{{ $qty($availableMilli) }} {{ $ingredient->unit }}</span>
        <span class="stat-note">Ngưỡng tối thiểu: {{ $qty((int) $ingredient->low_stock_milli) }}</span>
    </div>
    @if($canViewCost)
        <div class="stat">
            <span class="stat-label">Giá vốn bình quân</span>
            <span class="stat-value">{{ IngredientUnitService::formatDecimal($ingredient->avg_cost) }} ₫</span>
            <span class="stat-note">trên 1 {{ $ingredient->unit }}</span>
        </div>
    @endif
    <div class="stat">
        <span class="stat-label">{{ $canViewCost ? 'Giá trị tồn' : 'Tồn tối đa' }}</span>
        <span class="stat-value">{{ $canViewCost ? MoneyService::formatVnd($stockValueVnd) : ($ingredient->max_stock_milli !== null ? $qty((int) $ingredient->max_stock_milli).' '.$ingredient->unit : 'Không giới hạn') }}</span>
        <span class="stat-note">{{ $canViewCost ? 'Tối đa: '.($ingredient->max_stock_milli !== null ? $qty((int) $ingredient->max_stock_milli).' '.$ingredient->unit : 'Không giới hạn') : 'ngưỡng chống nhập dư' }}</span>
    </div>
</div>

<div class="row g-3 mb-3">
    <div class="col-lg-4">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-image me-2"></i>Hình ảnh & định danh</h2></div>
            <div class="card-body">
                <div class="mb-3 text-center">
                    @if($ingredient->image_path)
                        <img src="{{ asset($ingredient->image_path) }}" alt="{{ $ingredient->name }}" class="img-fluid rounded border" style="max-height:180px">
                    @else
                        <div class="border rounded bg-body-tertiary py-4 text-muted">Chưa có hình ảnh nhận diện</div>
                    @endif
                </div>
                @if($canManage)
                    <form method="post" action="{{ route('c02.ingredients.image', $ingredient->id) }}" enctype="multipart/form-data" class="d-grid gap-2">
                        @csrf
                        <input class="form-control form-control-sm" type="file" name="image" accept="image/jpeg,image/png,image/webp">
                        <div class="d-flex gap-2">
                            <button class="btn btn-sm btn-primary flex-grow-1" type="submit">Tải ảnh lên</button>
                            @if($ingredient->image_path)
                                <button class="btn btn-sm btn-outline-danger" type="submit" name="remove_image" value="1">Xóa ảnh</button>
                            @endif
                        </div>
                    </form>
                @endif
            </div>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-pencil-square me-2"></i>Chỉnh sửa thuộc tính nguyên liệu</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('c02.ingredients.update', $ingredient->id) }}" class="row g-2">
                    @csrf
                    @method('PUT')
                    <div class="col-md-3">
                        <label class="form-label small mb-1" for="edit-code">Mã nguyên liệu</label>
                        <input class="form-control form-control-sm" id="edit-code" name="code" value="{{ $ingredient->code }}" maxlength="30" @disabled(! $canManage)>
                    </div>
                    <div class="col-md-5">
                        <label class="form-label small mb-1" for="edit-name">Tên nguyên liệu *</label>
                        <input class="form-control form-control-sm" id="edit-name" name="name" value="{{ $ingredient->name }}" maxlength="100" required @disabled(! $canManage)>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small mb-1" for="edit-category">Nhóm nguyên liệu</label>
                        <input class="form-control form-control-sm" id="edit-category" name="category" value="{{ $ingredient->category }}" list="c02-edit-cats" maxlength="60" @disabled(! $canManage)>
                        <datalist id="c02-edit-cats">
                            @foreach($categories as $cat)
                                <option value="{{ $cat['name'] }}">
                            @endforeach
                        </datalist>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small mb-1" for="edit-unit">Đơn vị cơ sở *</label>
                        <input class="form-control form-control-sm" id="edit-unit" name="unit" value="{{ $ingredient->unit }}" maxlength="20" required @readonly($hasMovements) @disabled(! $canManage)>
                        @if($hasMovements)
                            <div class="form-text">Đã có giao dịch kho: khóa đơn vị cơ sở.</div>
                        @endif
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small mb-1" for="edit-purchase-unit">Đơn vị mua</label>
                        <input class="form-control form-control-sm" id="edit-purchase-unit" name="purchase_unit" value="{{ $ingredient->purchase_unit }}" maxlength="20" @disabled(! $canManage)>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small mb-1" for="edit-purchase-factor">Hệ số quy đổi</label>
                        <input class="form-control form-control-sm" id="edit-purchase-factor" name="purchase_factor" type="number" min="0.001" step="0.001" value="{{ $ingredient->purchase_factor !== null ? $ingredient->purchase_factor : '' }}" @disabled(! $canManage)>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small mb-1" for="edit-shelf-life">Hạn dùng (ngày)</label>
                        <input class="form-control form-control-sm" id="edit-shelf-life" name="shelf_life_days" type="number" min="1" max="3650" value="{{ $ingredient->shelf_life_days }}" @disabled(! $canManage)>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small mb-1" for="edit-low">Tồn tối thiểu</label>
                        <input class="form-control form-control-sm" id="edit-low" name="low_stock" type="number" min="0" step="0.001" value="{{ IngredientUnitService::toDecimal((int) $ingredient->low_stock_milli) }}" @disabled(! $canManage)>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small mb-1" for="edit-max">Tồn tối đa</label>
                        <input class="form-control form-control-sm" id="edit-max" name="max_stock" type="number" min="0" step="0.001" value="{{ $ingredient->max_stock_milli !== null ? IngredientUnitService::toDecimal((int) $ingredient->max_stock_milli) : '' }}" @disabled(! $canManage)>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small mb-1" for="edit-location">Vị trí lưu trữ</label>
                        <input class="form-control form-control-sm" id="edit-location" name="storage_location" value="{{ $ingredient->storage_location }}" maxlength="80" @disabled(! $canManage)>
                    </div>
                    <div class="col-md-12">
                        <label class="form-label small mb-1" for="edit-condition">Điều kiện bảo quản</label>
                        <input class="form-control form-control-sm" id="edit-condition" name="storage_condition" value="{{ $ingredient->storage_condition }}" maxlength="160" @disabled(! $canManage)>
                    </div>
                    <div class="col-md-8 d-flex align-items-center gap-3 pt-1">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="edit-packaging" name="is_packaging" value="1" @checked($ingredient->is_packaging) @disabled(! $canManage)>
                            <label class="form-check-label small" for="edit-packaging">Bao bì / vật tư tiêu hao</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="edit-semi" name="is_semi_finished" value="1" @checked($ingredient->is_semi_finished) @disabled(! $canManage)>
                            <label class="form-check-label small" for="edit-semi">Sơ chế / bán thành phẩm</label>
                        </div>
                    </div>
                    @if($canManage)
                        <div class="col-md-4 d-grid">
                            <button class="btn btn-sm btn-primary" type="submit">Cập nhật thuộc tính</button>
                        </div>
                    @endif
                </form>
            </div>
        </div>
    </div>
</div>

@if($canManage)
    <div class="row g-3 mb-3">
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-flag me-2"></i>Thiết lập tồn kho ban đầu</h2></div>
                <div class="card-body">
                    @if($hasOpening)
                        <div class="alert alert-secondary mb-0">
                            Tồn kho ban đầu đã được thiết lập cho nguyên liệu này. Mỗi kỳ khởi tạo chỉ thiết lập một lần.
                        </div>
                    @else
                        <form method="post" action="{{ route('c02.ingredients.opening', $ingredient->id) }}" class="row g-2">
                            @csrf
                            <input type="hidden" name="idempotency_key" value="{{ (string) Str::uuid() }}">
                            <div class="col-md-4">
                                <label class="form-label small mb-1" for="open-qty">Số lượng ({{ $ingredient->unit }})</label>
                                <input class="form-control form-control-sm" id="open-qty" name="quantity" type="number" min="0" step="0.001" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small mb-1" for="open-cost">Tổng giá trị (₫)</label>
                                <input class="form-control form-control-sm" id="open-cost" name="total_cost" type="number" min="0" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small mb-1" for="open-wh">Kho</label>
                                <select class="form-select form-select-sm" id="open-wh" name="warehouse_id">
                                    @foreach($warehouses as $w)
                                        <option value="{{ $w->id }}" @selected($w->is_default)>{{ $w->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small mb-1" for="open-lot">Mã lô</label>
                                <input class="form-control form-control-sm" id="open-lot" name="lot_code" placeholder="TON-DAU-{{ $ingredient->code ?: $ingredient->id }}">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small mb-1" for="open-exp">Hạn sử dụng</label>
                                <input class="form-control form-control-sm" id="open-exp" name="expires_on" type="date">
                            </div>
                            <div class="col-md-4 d-grid align-items-end">
                                <button class="btn btn-sm btn-primary mt-auto" type="submit">Lưu tồn đầu kỳ</button>
                            </div>
                        </form>
                    @endif
                </div>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-truck me-2"></i>{{ $canViewCost ? 'Nhập hàng & cập nhật giá vốn bình quân' : 'Nhập hàng theo lô' }}</h2></div>
                <div class="card-body">
                    <form method="post" action="{{ route('c02.ingredients.purchase', $ingredient->id) }}" class="row g-2">
                        @csrf
                        <input type="hidden" name="idempotency_key" value="{{ (string) Str::uuid() }}">
                        <div class="col-md-4">
                            <label class="form-label small mb-1" for="buy-qty">Số lượng nhập</label>
                            <div class="input-group input-group-sm">
                                <input class="form-control" id="buy-qty" name="quantity" type="number" min="0.001" step="0.001" required>
                                <select class="form-select" name="unit_choice" aria-label="Đơn vị nhập" style="max-width:6.5rem">
                                    <option value="base">{{ $ingredient->unit }}</option>
                                    @if($ingredient->purchase_unit)
                                        <option value="purchase" selected>{{ $ingredient->purchase_unit }}</option>
                                    @endif
                                </select>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small mb-1" for="buy-cost">Tổng tiền nhập (₫)</label>
                            <input class="form-control form-control-sm" id="buy-cost" name="total_cost" type="number" min="0" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small mb-1" for="buy-wh">Nhập vào kho</label>
                            <select class="form-select form-select-sm" id="buy-wh" name="warehouse_id">
                                @foreach($warehouses as $w)
                                    <option value="{{ $w->id }}" @selected($w->is_default)>{{ $w->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small mb-1" for="buy-lot">Mã lô</label>
                            <input class="form-control form-control-sm" id="buy-lot" name="lot_code" placeholder="Để trống tự sinh">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small mb-1" for="buy-exp">Hạn sử dụng</label>
                            <input class="form-control form-control-sm" id="buy-exp" name="expires_on" type="date">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small mb-1" for="buy-note">Ghi chú / NCC</label>
                            <input class="form-control form-control-sm" id="buy-note" name="note" maxlength="150" placeholder="Số hóa đơn / NCC">
                        </div>
                        <div class="col-12 d-flex justify-content-between align-items-center">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="buy-auto-exp" name="auto_expiry" value="1">
                                <label class="form-check-label small" for="buy-auto-exp">Tự tính hạn từ {{ $ingredient->shelf_life_days ?: '—' }} ngày</label>
                            </div>
                            <button class="btn btn-sm btn-success" type="submit" @disabled(! $ingredient->active)>Ghi nhập hàng</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
@endif

<div class="row g-3 mb-3">
    <div class="col-lg-5">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-building me-2"></i>Tồn & ngưỡng theo từng kho</h2></div>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th class="ps-3">Kho</th>
                            <th class="text-end">Tồn kho</th>
                            <th class="pe-3 text-end">Ngưỡng Min / Max</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($warehouseBreakdown as $row)
                            <tr>
                                <td class="ps-3">
                                    <div class="fw-semibold">{{ $row['warehouse']->name }}</div>
                                    @if($row['is_low'])<span class="badge bg-danger-subtle text-danger-emphasis">Dưới tối thiểu</span>@endif
                                    @if($row['is_over_max'])<span class="badge bg-warning text-dark">Vượt tối đa</span>@endif
                                </td>
                                <td class="text-end text-nowrap">{{ $qty($row['quantity_milli']) }} {{ $ingredient->unit }}</td>
                                <td class="pe-3 text-end">
                                    @if($canManage)
                                        <form method="post" action="{{ route('c02.ingredients.thresholds', $ingredient->id) }}" class="d-inline-flex gap-1 align-items-center">
                                            @csrf
                                            <input type="hidden" name="warehouse_id" value="{{ $row['warehouse']->id }}">
                                            <input class="form-control form-control-sm" style="width:5rem" name="low_stock" type="number" min="0" step="0.001" value="{{ IngredientUnitService::toDecimal($row['low_stock_milli']) }}" aria-label="Min">
                                            <input class="form-control form-control-sm" style="width:5rem" name="max_stock" type="number" min="0" step="0.001" value="{{ $row['max_stock_milli'] !== null ? IngredientUnitService::toDecimal($row['max_stock_milli']) : '' }}" placeholder="Max" aria-label="Max">
                                            <button class="btn btn-sm btn-outline-secondary" type="submit">Lưu</button>
                                        </form>
                                    @else
                                        <span class="small">{{ $qty($row['low_stock_milli']) }} / {{ $row['max_stock_milli'] !== null ? $qty($row['max_stock_milli']) : '—' }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-boxes me-2"></i>Danh sách lô & hạn sử dụng</h2></div>
            @if($lots->isEmpty())
                <div class="card-body text-muted">Chưa có dữ liệu lô hàng.</div>
            @else
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead>
                            <tr>
                                <th class="ps-3">Mã lô</th>
                                <th>Kho</th>
                                <th class="text-end">Số lượng còn</th>
                                <th>Hạn sử dụng</th>
                                <th class="pe-3">Nguồn nhập</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($lots as $lot)
                                <tr>
                                    <td class="ps-3"><code>{{ $lot->code }}</code></td>
                                    <td>{{ $lot->warehouse_name }}</td>
                                    <td class="text-end text-nowrap">{{ $qty((int) $lot->quantity_milli) }} {{ $ingredient->unit }}</td>
                                    <td>
                                        @if($lot->expires_on === null)
                                            <span class="text-muted">Không có hạn</span>
                                        @elseif($lot->expires_on < $today)
                                            <span class="badge bg-danger">Hết hạn ({{ \App\Support\VnDate::show($lot->expires_on) }})</span>
                                        @elseif($lot->expires_on <= $soonDate)
                                            <span class="badge bg-warning text-dark">Sắp hết ({{ \App\Support\VnDate::show($lot->expires_on) }})</span>
                                        @else
                                            <span class="badge bg-success-subtle text-success-emphasis">{{ \App\Support\VnDate::show($lot->expires_on) }}</span>
                                        @endif
                                    </td>
                                    <td class="pe-3 small text-muted">
                                        {{ $lot->stock_document_id ? 'Phiếu kho #'.$lot->stock_document_id : 'Nhập trực tiếp / Tồn đầu' }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
</div>

@if($ingredient->is_semi_finished)
    <div class="card mb-3">
        <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-beaker me-2"></i>Công thức sản xuất bán thành phẩm</h2></div>
        <div class="card-body">
            @if($semiFinishedRecipe)
                <div class="mb-3">
                    <strong>Sản lượng mẻ:</strong> {{ $qty($semiFinishedRecipe['yield_milli']) }} {{ $ingredient->unit }}
                    @if($canViewCost)
                        · <strong>Giá vốn ước tính/mẻ:</strong> {{ MoneyService::formatVnd($semiFinishedRecipe['batch_cost_vnd']) }}
                    @endif
                    @if($semiFinishedRecipe['instructions'])
                        <div class="small text-muted mt-1">Hướng dẫn: {{ $semiFinishedRecipe['instructions'] }}</div>
                    @endif
                    <ul class="mt-2 mb-0">
                        @foreach($semiFinishedRecipe['components'] as $comp)
                            <li>{{ $comp['name'] }}: {{ $qty($comp['quantity_milli']) }} {{ $comp['unit'] }}@if($canViewCost) ({{ MoneyService::formatVnd($comp['line_cost_vnd']) }})@endif</li>
                        @endforeach
                    </ul>
                </div>
            @else
                <p class="text-muted small">Chưa khai báo công thức thành phần cho bán thành phẩm này.</p>
            @endif
            @if($canManage && $activeIngredientsForSemi->isNotEmpty())
                <form method="post" action="{{ route('c02.ingredients.semi_finished', $ingredient->id) }}" class="row g-2 align-items-end">
                    @csrf
                    <div class="col-md-3">
                        <label class="form-label small mb-1" for="semi-yield">Sản lượng ({{ $ingredient->unit }})</label>
                        <input class="form-control form-control-sm" id="semi-yield" name="yield_quantity" type="number" min="0.001" step="0.001" value="{{ $semiFinishedRecipe ? IngredientUnitService::toDecimal($semiFinishedRecipe['yield_milli']) : '1' }}" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small mb-1" for="semi-comp-0">Nguyên liệu thành phần</label>
                        <select class="form-select form-select-sm" id="semi-comp-0" name="components[0][ingredient_id]" required>
                            @foreach($activeIngredientsForSemi as $compIng)
                                <option value="{{ $compIng->id }}">{{ $compIng->name }} ({{ $compIng->unit }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small mb-1" for="semi-qty-0">Định lượng</label>
                        <input class="form-control form-control-sm" id="semi-qty-0" name="components[0][quantity]" type="number" min="0.001" step="0.001" required>
                    </div>
                    <div class="col-md-3 d-grid">
                        <button class="btn btn-sm btn-primary" type="submit">Lưu công thức bán thành phẩm</button>
                    </div>
                    <div class="col-12">
                        <input class="form-control form-control-sm" name="instructions" maxlength="1000" value="{{ $semiFinishedRecipe['instructions'] ?? '' }}" placeholder="Hướng dẫn sơ chế / nấu ủ (tùy chọn)">
                    </div>
                </form>
            @endif
        </div>
    </div>
@endif

<div class="card">
    <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-clock-history me-2"></i>Lịch sử giá nhập & biến động kho</h2></div>
    @if($movements->isEmpty())
        <div class="card-body text-muted">Chưa có dữ liệu biến động kho.</div>
    @else
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Thời gian</th>
                        <th>Loại</th>
                        <th>Kho</th>
                        <th class="text-end">Thay đổi</th>
                        @if($canViewCost)
                            <th class="text-end">Đơn giá vốn / {{ $ingredient->unit }}</th>
                        @endif
                        <th>Diễn giải</th>
                        <th class="pe-3">Người thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($movements as $mv)
                        <tr>
                            <td class="ps-3 small text-muted text-nowrap">{{ \App\Support\VnDate::show($mv->created_at) }}</td>
                            <td><span class="badge bg-body-secondary text-body">{{ \App\Domains\Operations\Services\C04_Inventory\StockQueryService::MOVEMENT_LABELS[$mv->type] ?? $mv->type }}</span></td>
                            <td>{{ $mv->warehouse_name ?: '—' }}</td>
                            <td class="text-end text-nowrap {{ $mv->change_milli >= 0 ? 'text-success' : 'text-danger' }}">
                                {{ $mv->change_milli >= 0 ? '+' : '−' }}{{ $qty(abs((int) $mv->change_milli)) }} {{ $ingredient->unit }}
                            </td>
                            @if($canViewCost)
                                <td class="text-end text-nowrap">
                                    {{ $mv->unit_cost !== null ? IngredientUnitService::formatDecimal($mv->unit_cost).' ₫' : '—' }}
                                </td>
                            @endif
                            <td class="small">{{ $mv->reason }}</td>
                            <td class="pe-3 small">{{ $mv->user_name ?: 'Hệ thống' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
