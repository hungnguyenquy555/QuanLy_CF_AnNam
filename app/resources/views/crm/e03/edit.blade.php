@extends('layouts.metis')
@section('title', 'Chỉnh sửa khuyến mãi: '.$promotion->name.' · '.$shop['shop_name'])
@section('topbar', 'Chi tiết khuyến mãi')

@section('content')
@php
    use App\Domains\Shared\MoneyService;
    $cond = old('conditions', $promotion->conditions_decoded);
    $editKind = old('kind', $promotion->kind);
    $selChannels = $cond['channels'] ?? [];
    $selDays = array_map('intval', $cond['days_of_week'] ?? []);
    $selTiers = $cond['tiers'] ?? [];
    $selProducts = array_map('intval', $cond['product_ids'] ?? []);
    $selCategories = array_map('intval', $cond['category_ids'] ?? []);
    $selCombos = array_map('intval', $cond['combo_ids'] ?? []);
    $selBranches = array_map('intval', $cond['branch_ids'] ?? []);
    $selTargetProducts = array_map('intval', $cond['buy_x_get_y']['target_product_ids'] ?? []);
    $allowStackVal = is_array($cond['allow_stack_with'] ?? null) ? implode(', ', $cond['allow_stack_with']) : ($cond['allow_stack_with'] ?? '');
    $holidayDatesVal = is_array($cond['holiday']['dates'] ?? null) ? implode(', ', $cond['holiday']['dates']) : ($cond['holiday']['dates'] ?? '');
@endphp

<x-page-header
    title="{{ $promotion->name }}"
    subtitle="Mã: {{ $promotion->code }} · Phiên bản v{{ $promotion->version }} · Đã dùng {{ $promotion->usage_count }} lượt ({{ MoneyService::formatVnd((int) $promotion->budget_used) }})"
    :back="['url' => route('e03.index'), 'label' => 'Danh sách khuyến mãi']"
>
    @if($promotion->status !== 'active')
        <form method="post" action="{{ route('e03.activate', $promotion->id) }}" class="d-inline">
            @csrf
            <button class="btn btn-success" type="submit">Kích hoạt chương trình</button>
        </form>
    @else
        <form method="post" action="{{ route('e03.pause', $promotion->id) }}" class="d-inline">
            @csrf
            <button class="btn btn-warning" type="submit">Tạm dừng</button>
        </form>
    @endif

    @if($promotion->can_delete)
        <form method="post" action="{{ route('e03.destroy', $promotion->id) }}" class="d-inline" onsubmit="return confirm('Xóa bản nháp khuyến mãi này?');">
            @csrf
            @method('DELETE')
            <button class="btn btn-outline-danger" type="submit">Xóa nháp</button>
        </form>
    @endif
</x-page-header>

@if($promotion->usage_count > 0 || $promotion->was_activated)
    <div class="alert alert-info small mb-4">
        Chương trình này đã từng kích hoạt hoặc đã có lượt sử dụng. Khi lưu thay đổi, hệ thống tự động tăng <strong>phiên bản (version)</strong> và giữ nguyên giá trị ưu đãi trên các đơn hàng cũ.
    </div>
@endif

<div class="row g-4">
    <div class="col-lg-8">
        <form method="post" action="{{ route('e03.update', $promotion->id) }}">
            @csrf
            @method('PUT')

            <div class="card mb-4">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h2 class="h6 mb-0">Thông tin chương trình</h2>
                    <span class="badge bg-info-subtle text-info-emphasis">v{{ $promotion->version }} · {{ $promotion->status_label }}</span>
                </div>
                <div class="card-body row g-3">
                    <div class="col-md-7">
                        <label class="form-label" for="ed-name">Tên chương trình <span class="text-danger">*</span></label>
                        <input class="form-control" id="ed-name" name="name" maxlength="120" required value="{{ old('name', $promotion->name) }}">
                    </div>
                    <div class="col-md-5">
                        <label class="form-label" for="ed-code">Mã khuyến mãi</label>
                        <input class="form-control" id="ed-code" name="code" maxlength="40" value="{{ old('code', $promotion->code) }}">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="ed-kind">Loại khuyến mãi</label>
                        <select class="form-select" id="ed-kind" name="kind" required>
                            @foreach($kinds as $kKey => $kLabel)
                                <option value="{{ $kKey }}" @selected($editKind === $kKey)>{{ $kLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="ed-value">Giá trị</label>
                        <input class="form-control" id="ed-value" name="value" type="number" min="0" step="1" required value="{{ old('value', $promotion->value) }}">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="ed-max">Trần giảm tối đa (VND)</label>
                        <input class="form-control" id="ed-max" name="max_discount" type="number" min="0" step="1" value="{{ old('max_discount', $promotion->max_discount) }}">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="ed-min">Đơn tối thiểu (VND)</label>
                        <input class="form-control" id="ed-min" name="min_order" type="number" min="0" step="1" value="{{ old('min_order', $promotion->min_order) }}">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="ed-basis">Cơ sở đơn tối thiểu</label>
                        <select class="form-select" id="ed-basis" name="conditions[min_order_basis]">
                            <option value="before_discount" @selected(($cond['min_order_basis'] ?? 'before_discount') === 'before_discount')>Trước giảm giá</option>
                            <option value="after_discount" @selected(($cond['min_order_basis'] ?? '') === 'after_discount')>Sau giảm giá trước đó</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="ed-priority">Độ ưu tiên</label>
                        <input class="form-control" id="ed-priority" name="priority" type="number" step="1" value="{{ old('priority', $promotion->priority) }}">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="ed-starts">Bắt đầu hiệu lực</label>
                        <input class="form-control" id="ed-starts" name="starts_at" type="datetime-local" value="{{ old('starts_at', $promotion->starts_at ? \Carbon\CarbonImmutable::parse($promotion->starts_at)->format('Y-m-d\TH:i') : '') }}">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="ed-ends">Kết thúc hiệu lực</label>
                        <input class="form-control" id="ed-ends" name="ends_at" type="datetime-local" value="{{ old('ends_at', $promotion->ends_at ? \Carbon\CarbonImmutable::parse($promotion->ends_at)->format('Y-m-d\TH:i') : '') }}">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="ed-budget">Ngân sách tối đa (VND)</label>
                        <input class="form-control form-control-sm" id="ed-budget" name="budget_limit" type="number" min="1" step="1" value="{{ old('budget_limit', $promotion->budget_limit) }}">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="ed-usage">Tổng lượt tối đa</label>
                        <input class="form-control form-control-sm" id="ed-usage" name="usage_limit" type="number" min="1" step="1" value="{{ old('usage_limit', $promotion->usage_limit) }}">
                    </div>
                    <div class="col-md-4 d-flex align-items-end">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="ed-stack" name="stackable" value="1" @checked(old('stackable', $promotion->stackable))>
                            <label class="form-check-label" for="ed-stack">Cho phép cộng dồn</label>
                        </div>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label small" for="ed-per-cust">Giới hạn / khách</label>
                        <input class="form-control form-control-sm" id="ed-per-cust" name="conditions[per_customer_limit]" type="number" min="1" value="{{ $cond['per_customer_limit'] ?? '' }}">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small" for="ed-per-ord">Giới hạn / đơn</label>
                        <input class="form-control form-control-sm" id="ed-per-ord" name="conditions[per_order_limit]" type="number" min="1" value="{{ $cond['per_order_limit'] ?? '' }}">
                    </div>

                    <div class="col-md-6">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="ed-hh" name="conditions[happy_hour][enabled]" value="1" @checked(! empty($cond['happy_hour']['enabled']))>
                            <label class="form-check-label small fw-semibold" for="ed-hh">Happy Hour</label>
                        </div>
                        <div class="d-flex gap-2 mt-1">
                            <input class="form-control form-control-sm" name="conditions[happy_hour][start_hm]" value="{{ $cond['happy_hour']['start_hm'] ?? '' }}" placeholder="14:00">
                            <input class="form-control form-control-sm" name="conditions[happy_hour][end_hm]" value="{{ $cond['happy_hour']['end_hm'] ?? '' }}" placeholder="17:00">
                        </div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small d-block">Ngày trong tuần</label>
                        <div class="d-flex flex-wrap gap-2">
                            @foreach($daysOfWeek as $dNum => $dLabel)
                                <div class="form-check form-check-inline small">
                                    <input class="form-check-input" type="checkbox" name="conditions[days_of_week][]" value="{{ $dNum }}" id="ed-dow-{{ $dNum }}" @checked(in_array($dNum, $selDays, true))>
                                    <label class="form-check-label" for="ed-dow-{{ $dNum }}">{{ $dLabel }}</label>
                                </div>
                            @endforeach
                        </div>
                    </div>

                    <div class="col-md-6">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="ed-hol" name="conditions[holiday][enabled]" value="1" @checked(! empty($cond['holiday']['enabled']))>
                            <label class="form-check-label small fw-semibold" for="ed-hol">Ngày lễ</label>
                        </div>
                        <input class="form-control form-control-sm mt-1" name="conditions[holiday][dates]" value="{{ $holidayDatesVal }}" placeholder="YYYY-MM-DD">
                    </div>
                    <div class="col-md-6">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="ed-bday" name="conditions[birthday][enabled]" value="1" @checked(! empty($cond['birthday']['enabled']))>
                            <label class="form-check-label small fw-semibold" for="ed-bday">Sinh nhật</label>
                        </div>
                        <div class="d-flex gap-2 mt-1">
                            <input class="form-control form-control-sm" type="number" min="0" name="conditions[birthday][window_days]" value="{{ $cond['birthday']['window_days'] ?? 0 }}">
                            <input class="form-control form-control-sm" type="number" min="1" name="conditions[birthday][limit_per_year]" value="{{ $cond['birthday']['limit_per_year'] ?? 1 }}">
                        </div>
                    </div>

                    <div class="col-12">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="ed-newc" name="conditions[new_customer]" value="1" @checked(! empty($cond['new_customer']))>
                            <label class="form-check-label small" for="ed-newc">Chỉ áp dụng cho khách hàng mới</label>
                        </div>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label small d-block">Kênh bán</label>
                        @foreach($channels as $chKey => $chLabel)
                            <div class="form-check form-check-inline small">
                                <input class="form-check-input" type="checkbox" name="conditions[channels][]" value="{{ $chKey }}" id="ed-ch-{{ $chKey }}" @checked(in_array($chKey, $selChannels, true))>
                                <label class="form-check-label" for="ed-ch-{{ $chKey }}">{{ $chLabel }}</label>
                            </div>
                        @endforeach
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small d-block">Hạng thành viên</label>
                        @foreach($tiers as $tier)
                            <div class="form-check form-check-inline small">
                                <input class="form-check-input" type="checkbox" name="conditions[tiers][]" value="{{ $tier->code }}" id="ed-tier-{{ $tier->code }}" @checked(in_array($tier->code, $selTiers, true))>
                                <label class="form-check-label" for="ed-tier-{{ $tier->code }}">{{ $tier->name }}</label>
                            </div>
                        @endforeach
                    </div>

                    <div class="col-12">
                        <label class="form-label small d-block">Chi nhánh áp dụng (bỏ trống = toàn hệ thống)</label>
                        @foreach($branches as $b)
                            <div class="form-check form-check-inline small">
                                <input class="form-check-input" type="checkbox" name="conditions[branch_ids][]" value="{{ $b->id }}" id="ed-br-{{ $b->id }}" @checked(in_array((int) $b->id, $selBranches, true))>
                                <label class="form-check-label" for="ed-br-{{ $b->id }}">{{ $b->name }}</label>
                            </div>
                        @endforeach
                    </div>

                    <div class="col-12">
                        <label class="form-label small d-block">Danh mục áp dụng</label>
                        @foreach($categories as $cat)
                            <div class="form-check form-check-inline small">
                                <input class="form-check-input" type="checkbox" name="conditions[category_ids][]" value="{{ $cat->id }}" id="ed-cat-{{ $cat->id }}" @checked(in_array((int) $cat->id, $selCategories, true))>
                                <label class="form-check-label" for="ed-cat-{{ $cat->id }}">{{ $cat->name }}</label>
                            </div>
                        @endforeach
                    </div>

                    <div class="col-12">
                        <label class="form-label small d-block">Sản phẩm áp dụng</label>
                        <div class="d-flex flex-wrap gap-2" style="max-height: 140px; overflow-y: auto;">
                            @foreach($products as $product)
                                <div class="form-check form-check-inline small">
                                    <input class="form-check-input" type="checkbox" name="conditions[product_ids][]" value="{{ $product->id }}" id="ed-pr-{{ $product->id }}" @checked(in_array((int) $product->id, $selProducts, true))>
                                    <label class="form-check-label" for="ed-pr-{{ $product->id }}">{{ $product->name }}</label>
                                </div>
                            @endforeach
                        </div>
                    </div>

                    @if($editKind === 'buy_x_get_y')
                        <div class="col-md-3">
                            <label class="form-label small" for="ed-bxy-buy">Mua (X)</label>
                            <input class="form-control form-control-sm" id="ed-bxy-buy" type="number" min="1" name="conditions[buy_x_get_y][buy_qty]" value="{{ $cond['buy_x_get_y']['buy_qty'] ?? 1 }}">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small" for="ed-bxy-get">Tặng (Y)</label>
                            <input class="form-control form-control-sm" id="ed-bxy-get" type="number" min="1" name="conditions[buy_x_get_y][get_qty]" value="{{ $cond['buy_x_get_y']['get_qty'] ?? 1 }}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small" for="ed-bxy-gift">Món tặng (Y)</label>
                            <select class="form-select form-select-sm" id="ed-bxy-gift" name="conditions[buy_x_get_y][gift_product_id]">
                                <option value="">— Theo sản phẩm mua đầu tiên —</option>
                                @foreach($products as $product)
                                    <option value="{{ $product->id }}" @selected((string) ($cond['buy_x_get_y']['gift_product_id'] ?? '') === (string) $product->id)>{{ $product->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-12">
                            <label class="form-label small d-block">Sản phẩm điều kiện mua (X)</label>
                            @foreach($products as $product)
                                <div class="form-check form-check-inline small">
                                    <input class="form-check-input" type="checkbox" name="conditions[buy_x_get_y][target_product_ids][]" value="{{ $product->id }}" id="ed-bxy-t-{{ $product->id }}" @checked(in_array((int) $product->id, $selTargetProducts, true))>
                                    <label class="form-check-label" for="ed-bxy-t-{{ $product->id }}">{{ $product->name }}</label>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    @if($editKind === 'combo')
                        <div class="col-md-4">
                            <label class="form-label small" for="ed-combo-mode">Kiểu giảm combo</label>
                            <select class="form-select form-select-sm" id="ed-combo-mode" name="conditions[combo_discount_mode]">
                                <option value="fixed_amount" @selected(($cond['combo_discount_mode'] ?? 'fixed_amount') === 'fixed_amount')>Số tiền (VND)</option>
                                <option value="percent" @selected(($cond['combo_discount_mode'] ?? '') === 'percent')>Phần trăm (%)</option>
                            </select>
                        </div>
                        <div class="col-md-8">
                            <label class="form-label small d-block">Combo áp dụng</label>
                            @foreach($combos as $combo)
                                <div class="form-check form-check-inline small">
                                    <input class="form-check-input" type="checkbox" name="conditions[combo_ids][]" value="{{ $combo->id }}" id="ed-cb-{{ $combo->id }}" @checked(in_array((int) $combo->id, $selCombos, true))>
                                    <label class="form-check-label" for="ed-cb-{{ $combo->id }}">{{ $combo->code }} · {{ $combo->name }}</label>
                                </div>
                            @endforeach
                        </div>
                    @endif

                    <div class="col-12">
                        <label class="form-label small" for="ed-allow-stack">Được dùng chung với các mã</label>
                        <input class="form-control form-control-sm" id="ed-allow-stack" name="conditions[allow_stack_with]" value="{{ $allowStackVal }}">
                    </div>

                    <div class="col-md-8">
                        <input class="form-control form-control-sm" name="reason" maxlength="255" placeholder="Lý do chỉnh sửa (lưu nhật ký thao tác)">
                    </div>
                    <div class="col-md-4 text-end">
                        <button class="btn btn-primary btn-sm w-100" type="submit">Lưu thay đổi</button>
                    </div>
                </div>
            </div>
        </form>
    </div>

    <div class="col-lg-4">
        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0">Trạng thái sử dụng</h2></div>
            <div class="card-body small">
                <dl class="row mb-0">
                    <dt class="col-6">Trạng thái</dt><dd class="col-6">{{ $promotion->status_label }}</dd>
                    <dt class="col-6">Phiên bản</dt><dd class="col-6">v{{ $promotion->version }}</dd>
                    <dt class="col-6">Lượt đã dùng</dt><dd class="col-6">{{ $promotion->usage_count }} / {{ $promotion->usage_limit ?? '∞' }}</dd>
                    <dt class="col-6">Ngân sách đã dùng</dt><dd class="col-6">{{ MoneyService::formatVnd((int) $promotion->budget_used) }} / {{ $promotion->budget_limit !== null ? MoneyService::formatVnd((int) $promotion->budget_limit) : '∞' }}</dd>
                </dl>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0">Nhật ký thay đổi</h2></div>
            <div class="card-body p-0">
                @if($promotion->audit_logs->isEmpty())
                    <div class="p-3 text-center text-muted small">Chưa có dữ liệu</div>
                @else
                    <ul class="list-group list-group-flush small">
                        @foreach($promotion->audit_logs as $log)
                            <li class="list-group-item">
                                <div class="fw-semibold">{{ \App\Domains\System\Services\F04_Audit\AuditNames::action($log->action) }}</div>
                                <div class="text-muted">{{ $log->actor_name ?? 'Hệ thống' }} · {{ \App\Support\VnDate::show($log->created_at) }}</div>
                                @if($log->reason)
                                    <div>Lý do: {{ $log->reason }}</div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
