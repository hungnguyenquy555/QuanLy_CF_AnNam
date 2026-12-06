@extends('layouts.metis')
@section('title', 'Size, Topping & Tùy chọn · '.$shop['shop_name'])
@section('topbar', 'Size, Topping & Tùy chọn (D03)')
@section('content')
@php
    use App\Domains\Shared\InventoryService;
    use App\Domains\Shared\MoneyService;
    use Illuminate\Support\Str;
@endphp

<x-page-header
    title="Size, Topping & Tùy chọn món"
    subtitle="Cấu hình kích thước, mô hình giá chênh lệch, nhóm topping, tùy chọn đường/đá/nhiệt độ, định lượng nguyên liệu và đồng bộ trạng thái còn/hết."
>
    <form method="post" action="{{ route('d03.toppings.sync-stock') }}" class="d-inline">
        @csrf
        <input type="hidden" name="request_key" value="{{ (string) Str::uuid() }}">
        <input type="hidden" name="auto_enable" value="1">
        <button class="btn btn-outline-primary btn-sm" type="submit">
            <i class="bi bi-arrow-repeat me-1"></i>Đồng bộ topping theo tồn kho
        </button>
    </form>
</x-page-header>

@if(session('validation_preview'))
    @php($preview = session('validation_preview'))
    <div class="alert alert-info mb-4">
        <div class="fw-semibold mb-1"><i class="bi bi-calculator me-1"></i>Kết quả kiểm tra phía máy chủ: {{ $preview['product_name'] }}</div>
        <div class="small">
            Đơn giá: <strong>{{ $preview['formatted_unit_price'] }}</strong> ·
            Thành tiền ({{ $preview['quantity'] }}): <strong>{{ $preview['formatted_line_total'] }}</strong>
            @if(!empty($preview['size_name'])) · Size: {{ $preview['size_name'] }} @endif
        </div>
    </div>
@endif

<ul class="nav nav-tabs mb-4" id="d03Tabs" role="tablist">
    <li class="nav-item" role="presentation">
        <button class="nav-link active" id="tab-sizes-btn" data-bs-toggle="tab" data-bs-target="#tab-sizes" type="button" role="tab">
            <i class="bi bi-arrows-angle-expand me-1"></i>Kích thước (Size)
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link" id="tab-toppings-btn" data-bs-toggle="tab" data-bs-target="#tab-toppings" type="button" role="tab">
            <i class="bi bi-plus-circle me-1"></i>Nhóm &amp; Topping
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link" id="tab-options-btn" data-bs-toggle="tab" data-bs-target="#tab-options" type="button" role="tab">
            <i class="bi bi-sliders me-1"></i>Tùy chọn (Đường / Đá / Nhiệt độ)
        </button>
    </li>
    <li class="nav-item" role="presentation">
        <button class="nav-link" id="tab-validate-btn" data-bs-toggle="tab" data-bs-target="#tab-validate" type="button" role="tab">
            <i class="bi bi-shield-check me-1"></i>Kiểm thử quy tắc &amp; giá
        </button>
    </li>
</ul>

<div class="tab-content" id="d03TabContent">
    {{-- TAB 1: SIZES (D03.01..D03.03) --}}
    <div class="tab-pane fade show active" id="tab-sizes" role="tabpanel">
        @if($products->isEmpty())
            <div class="card"><div class="card-body text-muted">Chưa có dữ liệu sản phẩm.</div></div>
        @else
            <div class="row g-4">
                <div class="col-xl-8">
                    @foreach($products as $product)
                        @php($pSizes = $sizesByProduct->get($product->id, collect()))
                        <div class="card mb-3">
                            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                                <div>
                                    <strong>{{ $product->name }}</strong>
                                    <span class="text-muted small ms-2">Giá gốc: {{ MoneyService::formatVnd((int) $product->price) }}</span>
                                    @unless($product->available)<span class="badge bg-secondary-subtle text-secondary-emphasis ms-1">Ngừng bán</span>@endunless
                                </div>
                                <span class="badge text-bg-light border">{{ $pSizes->count() }} size</span>
                            </div>
                            <div class="card-body">
                                @if($pSizes->isEmpty())
                                    <p class="text-muted small mb-3">Chưa có dữ liệu size cho món này.</p>
                                @else
                                    <div class="table-responsive mb-3">
                                        <table class="table table-sm align-middle mb-0">
                                            <thead>
                                                <tr>
                                                    <th>Tên size</th>
                                                    <th>Thứ tự</th>
                                                    <th>Giá (VND)</th>
                                                    <th>Chênh lệch</th>
                                                    <th>Trạng thái</th>
                                                    <th class="text-end">Lưu</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach($pSizes as $size)
                                                    @php($delta = (int) $size->price - (int) $product->price)
                                                    <tr>
                                                        <td><input form="d03-size-{{ $size->id }}" class="form-control form-control-sm" name="name" value="{{ $size->name }}" maxlength="40" required></td>
                                                        <td style="width:90px"><input form="d03-size-{{ $size->id }}" class="form-control form-control-sm" name="sort_order" type="number" min="0" value="{{ $size->sort_order }}"></td>
                                                        <td style="width:130px"><input form="d03-size-{{ $size->id }}" class="form-control form-control-sm" name="price" type="number" min="0" max="100000000" value="{{ $size->price }}" required></td>
                                                        <td class="small text-muted">{{ $delta >= 0 ? '+'.MoneyService::formatVnd($delta) : MoneyService::formatVnd($delta) }}</td>
                                                        <td style="width:130px">
                                                            <select form="d03-size-{{ $size->id }}" class="form-select form-select-sm" name="available">
                                                                <option value="1" @selected($size->available)>Đang bán</option>
                                                                <option value="0" @selected(!$size->available)>Tạm tắt</option>
                                                            </select>
                                                        </td>
                                                        <td class="text-end">
                                                            <form id="d03-size-{{ $size->id }}" method="post" action="{{ route('d03.sizes.update', $size->id) }}">
                                                                @csrf
                                                                <input type="hidden" name="pricing_mode" value="fixed">
                                                                <button class="btn btn-sm btn-outline-secondary">Lưu</button>
                                                            </form>
                                                        </td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                @endif

                                <form method="post" action="{{ route('d03.sizes.store', $product->id) }}" class="row g-2 align-items-end">
                                    @csrf
                                    <input type="hidden" name="request_key" value="{{ (string) Str::uuid() }}">
                                    <div class="col-sm-3">
                                        <label class="form-label small mb-1">Tên / mã size</label>
                                        <input class="form-control form-control-sm" name="name" maxlength="40" required placeholder="VD: S, M, L">
                                    </div>
                                    <div class="col-sm-2">
                                        <label class="form-label small mb-1">Thứ tự</label>
                                        <input class="form-control form-control-sm" name="sort_order" type="number" min="0" value="{{ $pSizes->count() + 1 }}">
                                    </div>
                                    <div class="col-sm-3">
                                        <label class="form-label small mb-1">Mô hình giá</label>
                                        <select class="form-select form-select-sm" name="pricing_mode">
                                            <option value="fixed">Giá cố định</option>
                                            <option value="delta">Chênh lệch (+/- gốc)</option>
                                        </select>
                                    </div>
                                    <div class="col-sm-2">
                                        <label class="form-label small mb-1">Giá / Chênh lệch</label>
                                        <input class="form-control form-control-sm" name="price" type="number" min="0" max="100000000" placeholder="VND">
                                        <input class="form-control form-control-sm mt-1" name="price_delta" type="number" min="-100000000" max="100000000" placeholder="Delta (nếu chọn delta)">
                                    </div>
                                    <div class="col-sm-2 d-grid">
                                        <button class="btn btn-sm btn-primary"><i class="bi bi-plus-lg me-1"></i>Thêm</button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    @endforeach
                </div>

                <div class="col-xl-4">
                    <div class="card">
                        <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-clock-history me-1"></i>Lịch sử đổi giá size</h2></div>
                        @if($priceHistories->isEmpty())
                            <div class="card-body text-muted small">Chưa có dữ liệu lịch sử đổi giá size.</div>
                        @else
                            <ul class="list-group list-group-flush small">
                                @foreach($priceHistories as $hist)
                                    <li class="list-group-item">
                                        <div class="fw-semibold">{{ $hist->product_name }} · Size {{ $hist->size_name ?? '—' }}</div>
                                        <div>{{ MoneyService::formatVnd((int) $hist->old_price) }} → <strong>{{ MoneyService::formatVnd((int) $hist->new_price) }}</strong></div>
                                        <div class="text-muted">{{ $hist->reason ?? 'Cập nhật giá' }}</div>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                </div>
            </div>
        @endif
    </div>

    {{-- TAB 2: TOPPINGS (D03.04..D03.09, D03.18) --}}
    <div class="tab-pane fade" id="tab-toppings" role="tabpanel">
        <div class="row g-4 mb-4">
            <div class="col-lg-5">
                <div class="card h-100">
                    <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-collection me-1"></i>Tạo nhóm topping (D03.04)</h2></div>
                    <div class="card-body">
                        <form method="post" action="{{ route('d03.topping-groups.store') }}" class="row g-2">
                            @csrf
                            <input type="hidden" name="request_key" value="{{ (string) Str::uuid() }}">
                            <div class="col-sm-5">
                                <label class="form-label small">Mã nhóm</label>
                                <input class="form-control form-control-sm" name="code" required maxlength="40" placeholder="VD: TOP_TRAN_CHAU">
                            </div>
                            <div class="col-sm-7">
                                <label class="form-label small">Tên nhóm topping</label>
                                <input class="form-control form-control-sm" name="name" required maxlength="60" placeholder="VD: Trân châu &amp; Thạch">
                            </div>
                            <div class="col-sm-4">
                                <label class="form-label small">Chọn tối thiểu</label>
                                <input class="form-control form-control-sm" name="min_select" type="number" min="0" max="20" value="0">
                            </div>
                            <div class="col-sm-4">
                                <label class="form-label small">Chọn tối đa</label>
                                <input class="form-control form-control-sm" name="max_select" type="number" min="1" max="20" value="3" required>
                            </div>
                            <div class="col-sm-4 d-flex align-items-end">
                                <div class="form-check mb-1">
                                    <input type="hidden" name="required" value="0">
                                    <input class="form-check-input" type="checkbox" name="required" value="1" id="top-group-req">
                                    <label class="form-check-label small" for="top-group-req">Bắt buộc</label>
                                </div>
                            </div>
                            <div class="col-12 mt-2">
                                <button class="btn btn-primary btn-sm">Tạo nhóm topping</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-lg-7">
                <div class="card h-100">
                    <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-plus-circle me-1"></i>Thêm topping mới &amp; gán sản phẩm (D03.05..D03.09)</h2></div>
                    <div class="card-body">
                        <form method="post" action="{{ route('d03.toppings.store') }}" class="row g-2">
                            @csrf
                            <input type="hidden" name="request_key" value="{{ (string) Str::uuid() }}">
                            <div class="col-sm-4">
                                <label class="form-label small">Nhóm topping</label>
                                <select class="form-select form-select-sm" name="topping_group_id">
                                    <option value="">Nhóm mặc định (Topping chung)</option>
                                    @foreach($toppingGroups as $tg)
                                        <option value="{{ $tg->id }}">{{ $tg->name }} ({{ $tg->code }})</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-sm-4">
                                <label class="form-label small">Mã topping</label>
                                <input class="form-control form-control-sm" name="code" maxlength="40" placeholder="VD: TP_TC_TRANG">
                            </div>
                            <div class="col-sm-4">
                                <label class="form-label small">Tên topping</label>
                                <input class="form-control form-control-sm" name="name" maxlength="60" required placeholder="VD: Trân châu trắng">
                            </div>
                            <div class="col-sm-3">
                                <label class="form-label small">Giá (VND)</label>
                                <input class="form-control form-control-sm" name="price" type="number" min="0" max="100000000" required value="7000">
                            </div>
                            <div class="col-sm-2">
                                <label class="form-label small">SL tối đa</label>
                                <input class="form-control form-control-sm" name="max_quantity" type="number" min="1" max="20" value="3">
                            </div>
                            <div class="col-sm-4">
                                <label class="form-label small">Nguyên liệu BOM</label>
                                <select class="form-select form-select-sm" name="ingredient_id">
                                    <option value="">Không liên kết kho</option>
                                    @foreach($ingredients as $ing)
                                        <option value="{{ $ing->id }}">{{ $ing->name }} ({{ $ing->unit }})</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-sm-3">
                                <label class="form-label small">Định lượng</label>
                                <input class="form-control form-control-sm" name="quantity_decimal" placeholder="VD: 25.000">
                            </div>
                            <div class="col-12">
                                <label class="form-label small">Gán cho sản phẩm (tùy chọn)</label>
                                <select class="form-select form-select-sm" name="product_ids[]" multiple size="3">
                                    @foreach($products as $product)
                                        <option value="{{ $product->id }}">{{ $product->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-12 mt-2">
                                <button class="btn btn-primary btn-sm">Thêm topping</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0">Danh sách nhóm topping</h2></div>
            @if($toppingGroups->isEmpty())
                <div class="card-body text-muted small">Chưa có dữ liệu nhóm topping.</div>
            @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th>Mã</th><th>Tên nhóm</th><th>Min</th><th>Max</th><th>Bắt buộc</th><th class="text-end">Lưu</th></tr></thead>
                        <tbody>
                            @foreach($toppingGroups as $tg)
                                <tr>
                                    <td class="font-monospace small">{{ $tg->code }}</td>
                                    <td><input form="tg-{{ $tg->id }}" class="form-control form-control-sm" name="name" value="{{ $tg->name }}" required></td>
                                    <td style="width:90px"><input form="tg-{{ $tg->id }}" class="form-control form-control-sm" name="min_select" type="number" min="0" max="20" value="{{ $tg->min_select }}"></td>
                                    <td style="width:90px"><input form="tg-{{ $tg->id }}" class="form-control form-control-sm" name="max_select" type="number" min="1" max="20" value="{{ $tg->max_select }}"></td>
                                    <td>
                                        <input form="tg-{{ $tg->id }}" type="hidden" name="required" value="0">
                                        <input form="tg-{{ $tg->id }}" class="form-check-input" type="checkbox" name="required" value="1" @checked($tg->required)>
                                    </td>
                                    <td class="text-end">
                                        <form id="tg-{{ $tg->id }}" method="post" action="{{ route('d03.topping-groups.update', $tg->id) }}">@csrf
                                            <button class="btn btn-sm btn-outline-secondary">Lưu</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0">Topping đã gán theo từng sản phẩm</h2></div>
            @if($toppingsByProduct->isEmpty())
                <div class="card-body text-muted small">Chưa có dữ liệu topping theo sản phẩm.</div>
            @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Sản phẩm</th>
                                <th>Mã</th>
                                <th>Tên topping</th>
                                <th>Giá (VND)</th>
                                <th>Tối đa</th>
                                <th>Định mức NL</th>
                                <th>Trạng thái</th>
                                <th class="text-end">Thao tác</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($products as $product)
                                @foreach($toppingsByProduct->get($product->id, collect()) as $tp)
                                    @php($recipes = $toppingRecipes->get($tp->id, collect()))
                                    <tr>
                                        <td class="small fw-semibold">{{ $product->name }}</td>
                                        <td style="width:120px"><input form="tp-{{ $tp->id }}" class="form-control form-control-sm font-monospace" name="code" value="{{ $tp->code }}" maxlength="40"></td>
                                        <td><input form="tp-{{ $tp->id }}" class="form-control form-control-sm" name="name" value="{{ $tp->name }}" maxlength="60" required></td>
                                        <td style="width:120px"><input form="tp-{{ $tp->id }}" class="form-control form-control-sm" name="price" type="number" min="0" max="100000000" value="{{ $tp->price }}" required></td>
                                        <td style="width:80px"><input form="tp-{{ $tp->id }}" class="form-control form-control-sm" name="max_quantity" type="number" min="1" max="20" value="{{ $tp->max_quantity ?? 5 }}"></td>
                                        <td class="small text-muted">
                                            @if($recipes->isEmpty())
                                                Chưa liên kết
                                            @else
                                                @foreach($recipes as $r)
                                                    {{ $r->ingredient_name }}: {{ InventoryService::milliToDecimal((int) $r->quantity_milli) }} {{ $r->ingredient_unit }}<br>
                                                @endforeach
                                            @endif
                                        </td>
                                        <td>
                                            <span class="badge {{ $tp->available ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' }}">
                                                {{ $tp->available ? 'Còn' : 'Hết / Tắt' }}
                                            </span>
                                        </td>
                                        <td class="text-end text-nowrap">
                                            <form id="tp-{{ $tp->id }}" method="post" action="{{ route('d03.toppings.update', $tp->id) }}" class="d-inline">@csrf
                                                <button class="btn btn-sm btn-outline-secondary">Lưu</button>
                                            </form>
                                            <form method="post" action="{{ route('d03.toppings.availability', $tp->id) }}" class="d-inline">@csrf
                                                <input type="hidden" name="available" value="{{ $tp->available ? 0 : 1 }}">
                                                <button class="btn btn-sm {{ $tp->available ? 'btn-outline-danger' : 'btn-outline-success' }}">
                                                    {{ $tp->available ? 'Tắt' : 'Bật' }}
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                @endforeach
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>

    {{-- TAB 3: OPTION GROUPS (D03.10..D03.17) --}}
    <div class="tab-pane fade" id="tab-options" role="tabpanel">
        @if($optionGroups->isEmpty())
            <div class="alert alert-light border">Chưa có dữ liệu nhóm tùy chọn.</div>
        @endif

        <div class="row g-3 mb-4">
            @foreach($optionGroups as $group)
                @php($gValues = $optionValuesByGroup->get($group->id, collect()))
                <div class="col-md-6 col-xl-4">
                    <div class="card h-100">
                        <div class="card-header">
                            <form method="post" action="{{ route('d03.option-groups.update', $group->id) }}" class="row g-2 align-items-center">
                                @csrf
                                <div class="col-7">
                                    <input class="form-control form-control-sm fw-semibold" name="name" value="{{ $group->name }}" maxlength="60" required>
                                </div>
                                <div class="col-5 text-end">
                                    <input type="hidden" name="required" value="0">
                                    <label class="small me-2"><input type="checkbox" class="form-check-input" name="required" value="1" @checked($group->required)> Bắt buộc</label>
                                    <button class="btn btn-sm btn-outline-secondary">Lưu</button>
                                </div>
                                <div class="col-6">
                                    <div class="input-group input-group-sm">
                                        <span class="input-group-text">Min</span>
                                        <input class="form-control" name="min_select" type="number" min="0" max="20" value="{{ $group->min_select }}">
                                    </div>
                                </div>
                                <div class="col-6">
                                    <div class="input-group input-group-sm">
                                        <span class="input-group-text">Max</span>
                                        <input class="form-control" name="max_select" type="number" min="1" max="20" value="{{ $group->max_select }}">
                                    </div>
                                </div>
                            </form>
                        </div>

                        <ul class="list-group list-group-flush">
                            @if($gValues->isEmpty())
                                <li class="list-group-item text-muted small">Chưa có dữ liệu lựa chọn.</li>
                            @else
                                @foreach($gValues as $value)
                                    <li class="list-group-item {{ $value->available ? '' : 'text-muted' }}">
                                        <div class="d-flex justify-content-between align-items-center">
                                            <div>
                                                <strong>{{ $value->name }}</strong>
                                                @if((int) $value->price_delta > 0)
                                                    <span class="badge bg-warning-subtle text-warning-emphasis ms-1">+{{ MoneyService::formatVnd((int) $value->price_delta) }}</span>
                                                @endif
                                                @if($value->is_default)
                                                    <span class="badge bg-primary-subtle text-primary-emphasis ms-1">Mặc định</span>
                                                @endif
                                                @unless($value->available)
                                                    <span class="badge bg-secondary-subtle text-secondary-emphasis ms-1">Đang tắt</span>
                                                @endunless
                                                @if($value->ingredient_id)
                                                    <div class="small text-muted">
                                                        NL: {{ $value->ingredient_name }} ({{ InventoryService::milliToDecimal((int) $value->quantity_milli) }} {{ $value->ingredient_unit }})
                                                    </div>
                                                @endif
                                            </div>
                                            <div class="d-flex gap-1">
                                                @if(! $value->is_default && $value->available)
                                                    <form method="post" action="{{ route('d03.option-values.update', $value->id) }}">@csrf
                                                        <input type="hidden" name="action" value="default">
                                                        <button class="btn btn-sm btn-link p-0">Mặc định</button>
                                                    </form>
                                                @endif
                                                @unless($value->is_default)
                                                    <form method="post" action="{{ route('d03.option-values.update', $value->id) }}">@csrf
                                                        <input type="hidden" name="action" value="toggle">
                                                        <button class="btn btn-sm btn-link p-0 ms-2 {{ $value->available ? 'text-danger' : '' }}">{{ $value->available ? 'Tắt' : 'Bật' }}</button>
                                                    </form>
                                                @endunless
                                            </div>
                                        </div>
                                    </li>
                                @endforeach
                            @endif
                        </ul>

                        <div class="card-footer">
                            <form method="post" action="{{ route('d03.option-groups.values.store', $group->id) }}" class="row g-1">
                                @csrf
                                <div class="col-6"><input class="form-control form-control-sm" name="name" maxlength="40" required placeholder="Tên lựa chọn"></div>
                                <div class="col-6"><input class="form-control form-control-sm" name="price_delta" type="number" min="0" max="100000000" value="0" placeholder="Phụ thu (VND)"></div>
                                <div class="col-7">
                                    <select class="form-select form-select-sm" name="ingredient_id">
                                        <option value="">Không gắn NL</option>
                                        @foreach($ingredients as $ing)
                                            <option value="{{ $ing->id }}">{{ $ing->name }} ({{ $ing->unit }})</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-5"><input class="form-control form-control-sm" name="quantity_decimal" placeholder="Delta NL"></div>
                                <div class="col-12 d-grid mt-1"><button class="btn btn-sm btn-outline-primary">Thêm lựa chọn</button></div>
                            </form>
                        </div>
                    </div>
                </div>
            @endforeach

            <div class="col-md-6 col-xl-4">
                <div class="card h-100 border-dashed">
                    <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-plus-lg me-1"></i>Tạo nhóm tùy chọn riêng (D03.13)</h2></div>
                    <div class="card-body">
                        <form method="post" action="{{ route('d03.option-groups.store') }}">
                            @csrf
                            <input type="hidden" name="request_key" value="{{ (string) Str::uuid() }}">
                            <div class="mb-2">
                                <label class="form-label small">Mã nhóm</label>
                                <input class="form-control form-control-sm" name="code" maxlength="40" placeholder="VD: OPT_SHOT">
                            </div>
                            <div class="mb-2">
                                <label class="form-label small">Tên nhóm</label>
                                <input class="form-control form-control-sm" name="name" maxlength="60" required placeholder="VD: Shot Espresso / Sữa">
                            </div>
                            <div class="row g-2 mb-2">
                                <div class="col-4"><label class="form-label small">Min</label><input class="form-control form-control-sm" name="min_select" type="number" min="0" max="20" value="0"></div>
                                <div class="col-4"><label class="form-label small">Max</label><input class="form-control form-control-sm" name="max_select" type="number" min="1" max="20" value="1"></div>
                                <div class="col-4 d-flex align-items-end">
                                    <div class="form-check mb-1">
                                        <input type="hidden" name="required" value="0">
                                        <input class="form-check-input" type="checkbox" name="required" value="1" id="opt-grp-req">
                                        <label class="form-check-label small" for="opt-grp-req">Bắt buộc</label>
                                    </div>
                                </div>
                            </div>
                            <div class="mb-2">
                                <label class="form-label small">Các lựa chọn (mỗi dòng 1 lựa chọn, dòng đầu mặc định)</label>
                                <textarea class="form-control form-control-sm" name="values" rows="3" required placeholder="Bình thường&#10;Thêm 1 shot&#10;Ít sữa"></textarea>
                            </div>
                            <button class="btn btn-primary btn-sm w-100">Tạo nhóm tùy chọn</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        <form method="post" action="{{ route('d03.option-groups.assign') }}" class="card">
            @csrf
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0"><i class="bi bi-ui-checks-grid me-1"></i>Gán nhóm tùy chọn cho sản phẩm</h2>
                <button class="btn btn-primary btn-sm">Lưu phân bổ</button>
            </div>
            @if($products->isEmpty() || $optionGroups->isEmpty())
                <div class="card-body text-muted small">Chưa có dữ liệu sản phẩm hoặc nhóm tùy chọn.</div>
            @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Sản phẩm</th>
                                @foreach($optionGroups as $group)
                                    <th class="text-center">{{ $group->name }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($products as $product)
                                <tr>
                                    <td>{{ $product->name }}</td>
                                    @foreach($optionGroups as $group)
                                        <td class="text-center">
                                            <input class="form-check-input" type="checkbox" name="assignments[{{ $product->id }}][]" value="{{ $group->id }}" @checked(in_array($group->id, $assignedOptionGroups[$product->id] ?? [], true))>
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </form>
    </div>

    {{-- TAB 4: SERVER VALIDATION PREVIEW --}}
    <div class="tab-pane fade" id="tab-validate" role="tabpanel">
        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0">Kiểm thử quy tắc chọn &amp; tính phụ thu trên máy chủ</h2></div>
            <div class="card-body">
                @if($products->isEmpty())
                    <p class="text-muted small mb-0">Chưa có dữ liệu sản phẩm để kiểm thử.</p>
                @else
                    <form method="post" action="{{ route('d03.validate') }}" class="row g-3">
                        @csrf
                        <div class="col-md-5">
                            <label class="form-label small">Sản phẩm</label>
                            <select class="form-select form-select-sm" name="product_id" required>
                                @foreach($products as $product)
                                    <option value="{{ $product->id }}">{{ $product->name }} ({{ MoneyService::formatVnd((int) $product->price) }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small">Mã size (nếu có)</label>
                            <input class="form-control form-control-sm" name="size_id" type="number" min="1" placeholder="ID size">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small">Số lượng</label>
                            <input class="form-control form-control-sm" name="quantity" type="number" min="1" max="100" value="1">
                        </div>
                        <div class="col-md-2 d-flex align-items-end">
                            <button class="btn btn-primary btn-sm w-100">Kiểm tra</button>
                        </div>
                    </form>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
