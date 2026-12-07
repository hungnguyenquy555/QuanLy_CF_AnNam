@extends('layouts.metis')
@section('title', 'Tạo khuyến mãi mới · '.$shop['shop_name'])
@section('topbar', 'Tạo chương trình khuyến mãi (E03.01)')

@section('content')
@php
    use Illuminate\Support\Str;
    $cond = old('conditions', []);
    $oldKind = old('kind', 'percent');
    $oldChannels = $cond['channels'] ?? array_keys($channels);
    $oldDays = array_map('intval', $cond['days_of_week'] ?? []);
    $oldTiers = $cond['tiers'] ?? [];
    $oldProducts = array_map('intval', $cond['product_ids'] ?? []);
    $oldCategories = array_map('intval', $cond['category_ids'] ?? []);
    $oldCombos = array_map('intval', $cond['combo_ids'] ?? []);
    $oldBranches = array_map('intval', $cond['branch_ids'] ?? []);
    $oldTargetProducts = array_map('intval', $cond['buy_x_get_y']['target_product_ids'] ?? []);
    $oldAllowStack = is_array($cond['allow_stack_with'] ?? null) ? implode(', ', $cond['allow_stack_with']) : ($cond['allow_stack_with'] ?? '');
    $oldHolidayDates = is_array($cond['holiday']['dates'] ?? null) ? implode(', ', $cond['holiday']['dates']) : ($cond['holiday']['dates'] ?? '');
@endphp

<x-page-header
    title="Tạo chương trình khuyến mãi (E03.01)"
    subtitle="Chương trình mới luôn được lưu ở trạng thái bản nháp (draft, v1) để kiểm tra trước khi kích hoạt."
    :back="['url' => route('e03.index'), 'label' => 'Danh sách khuyến mãi']"
/>

<form method="post" action="{{ route('e03.store') }}" class="row g-4">
    @csrf
    <input type="hidden" name="request_key" value="{{ old('request_key', (string) Str::uuid()) }}">

    <div class="col-lg-8">
        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0">Thông tin cơ bản &amp; Mức giảm</h2></div>
            <div class="card-body row g-3">
                <div class="col-md-7">
                    <label class="form-label" for="e03-name">Tên chương trình <span class="text-danger">*</span></label>
                    <input class="form-control" id="e03-name" name="name" maxlength="120" required value="{{ old('name') }}" placeholder="Ví dụ: Happy Hour Chiều Thứ 6">
                </div>
                <div class="col-md-5">
                    <label class="form-label" for="e03-code">Mã khuyến mãi</label>
                    <input class="form-control" id="e03-code" name="code" maxlength="40" value="{{ old('code') }}" placeholder="Tự sinh nếu để trống">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="e03-kind">Loại khuyến mãi <span class="text-danger">*</span></label>
                    <select class="form-select" id="e03-kind" name="kind" required>
                        @foreach($kinds as $kKey => $kLabel)
                            <option value="{{ $kKey }}" @selected($oldKind === $kKey)>{{ $kLabel }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="e03-value">Giá trị (% hoặc VND) <span class="text-danger">*</span></label>
                    <input class="form-control" id="e03-value" name="value" type="number" min="0" step="1" required value="{{ old('value', 0) }}">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="e03-max-discount">Trần giảm tối đa (VND)</label>
                    <input class="form-control" id="e03-max-discount" name="max_discount" type="number" min="0" step="1" value="{{ old('max_discount') }}" placeholder="Không giới hạn">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="e03-min-order">Đơn hàng tối thiểu (VND)</label>
                    <input class="form-control" id="e03-min-order" name="min_order" type="number" min="0" step="1" value="{{ old('min_order', 0) }}">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="e03-min-basis">Cơ sở xét đơn tối thiểu</label>
                    <select class="form-select" id="e03-min-basis" name="conditions[min_order_basis]">
                        <option value="before_discount" @selected(($cond['min_order_basis'] ?? 'before_discount') === 'before_discount')>Trước giảm giá</option>
                        <option value="after_discount" @selected(($cond['min_order_basis'] ?? '') === 'after_discount')>Sau giảm giá cộng dồn trước đó</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="e03-priority">Độ ưu tiên (số lớn hơn xét trước)</label>
                    <input class="form-control" id="e03-priority" name="priority" type="number" step="1" value="{{ old('priority', 10) }}">
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="e03-starts">Bắt đầu hiệu lực (Asia/Ho_Chi_Minh)</label>
                    <input class="form-control" id="e03-starts" name="starts_at" type="datetime-local" value="{{ old('starts_at') }}">
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="e03-ends">Kết thúc hiệu lực (Asia/Ho_Chi_Minh)</label>
                    <input class="form-control" id="e03-ends" name="ends_at" type="datetime-local" value="{{ old('ends_at') }}">
                </div>
            </div>
        </div>

        <div class="card mb-4" id="e03-bxy-card">
            <div class="card-header"><h2 class="h6 mb-0">Cấu hình Mua X tặng Y (E03.07)</h2></div>
            <div class="card-body row g-3">
                <div class="col-md-3">
                    <label class="form-label small" for="bxy-buy">Số lượng mua (X)</label>
                    <input class="form-control form-control-sm" id="bxy-buy" type="number" min="1" name="conditions[buy_x_get_y][buy_qty]" value="{{ $cond['buy_x_get_y']['buy_qty'] ?? 2 }}">
                </div>
                <div class="col-md-3">
                    <label class="form-label small" for="bxy-get">Số lượng tặng (Y)</label>
                    <input class="form-control form-control-sm" id="bxy-get" type="number" min="1" name="conditions[buy_x_get_y][get_qty]" value="{{ $cond['buy_x_get_y']['get_qty'] ?? 1 }}">
                </div>
                <div class="col-md-6">
                    <label class="form-label small" for="bxy-gift">Sản phẩm tặng (Y)</label>
                    <select class="form-select form-select-sm" id="bxy-gift" name="conditions[buy_x_get_y][gift_product_id]">
                        <option value="">— Tự lấy theo sản phẩm mua đầu tiên —</option>
                        @foreach($products as $product)
                            <option value="{{ $product->id }}" @selected((string) ($cond['buy_x_get_y']['gift_product_id'] ?? '') === (string) $product->id)>{{ $product->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12">
                    <label class="form-label small">Sản phẩm điều kiện mua (X)</label>
                    <div class="d-flex flex-wrap gap-2">
                        @foreach($products as $product)
                            <div class="form-check form-check-inline small">
                                <input class="form-check-input" type="checkbox" name="conditions[buy_x_get_y][target_product_ids][]" value="{{ $product->id }}" id="bxy-t-{{ $product->id }}" @checked(in_array((int) $product->id, $oldTargetProducts, true))>
                                <label class="form-check-label" for="bxy-t-{{ $product->id }}">{{ $product->name }}</label>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        </div>

        <div class="card mb-4" id="e03-combo-card">
            <div class="card-header"><h2 class="h6 mb-0">Cấu hình khuyến mãi Combo (E03.08)</h2></div>
            <div class="card-body row g-3">
                <div class="col-md-4">
                    <label class="form-label small" for="combo-mode">Cách tính giảm combo</label>
                    <select class="form-select form-select-sm" id="combo-mode" name="conditions[combo_discount_mode]">
                        <option value="fixed_amount" @selected(($cond['combo_discount_mode'] ?? 'fixed_amount') === 'fixed_amount')>Số tiền cố định (VND)</option>
                        <option value="percent" @selected(($cond['combo_discount_mode'] ?? '') === 'percent')>Phần trăm (%)</option>
                    </select>
                </div>
                <div class="col-12">
                    <label class="form-label small">Các gói Combo áp dụng</label>
                    <div class="d-flex flex-wrap gap-2">
                        @forelse($combos as $combo)
                            <div class="form-check form-check-inline small">
                                <input class="form-check-input" type="checkbox" name="conditions[combo_ids][]" value="{{ $combo->id }}" id="cb-{{ $combo->id }}" @checked(in_array((int) $combo->id, $oldCombos, true))>
                                <label class="form-check-label" for="cb-{{ $combo->id }}">{{ $combo->code }} · {{ $combo->name }}</label>
                            </div>
                        @empty
                            <span class="text-muted small">Chưa có combo đang bật.</span>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0">Điều kiện thời gian, khách hàng &amp; phạm vi (E03.09..E03.19)</h2></div>
            <div class="card-body row g-3">
                <div class="col-md-4">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="hh-enabled" name="conditions[happy_hour][enabled]" value="1" @checked(! empty($cond['happy_hour']['enabled']))>
                        <label class="form-check-label fw-semibold" for="hh-enabled">Khung giờ Happy Hour</label>
                    </div>
                    <div class="d-flex gap-2 mt-2">
                        <input class="form-control form-control-sm" type="text" name="conditions[happy_hour][start_hm]" value="{{ $cond['happy_hour']['start_hm'] ?? '' }}" placeholder="14:00" maxlength="5">
                        <input class="form-control form-control-sm" type="text" name="conditions[happy_hour][end_hm]" value="{{ $cond['happy_hour']['end_hm'] ?? '' }}" placeholder="17:00" maxlength="5">
                    </div>
                    <div class="form-text">Hỗ trợ qua ngày (VD: 22:00 → 02:00).</div>
                </div>
                <div class="col-md-8">
                    <label class="form-label small d-block">Ngày trong tuần áp dụng</label>
                    <div class="d-flex flex-wrap gap-2">
                        @foreach($daysOfWeek as $dNum => $dLabel)
                            <div class="form-check form-check-inline small">
                                <input class="form-check-input" type="checkbox" name="conditions[days_of_week][]" value="{{ $dNum }}" id="dow-{{ $dNum }}" @checked(in_array($dNum, $oldDays, true))>
                                <label class="form-check-label" for="dow-{{ $dNum }}">{{ $dLabel }}</label>
                            </div>
                        @endforeach
                    </div>
                </div>

                <div class="col-md-6">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="hol-enabled" name="conditions[holiday][enabled]" value="1" @checked(! empty($cond['holiday']['enabled']))>
                        <label class="form-check-label fw-semibold" for="hol-enabled">Chỉ áp dụng vào ngày lễ</label>
                    </div>
                    <input class="form-control form-control-sm mt-2" name="conditions[holiday][dates]" value="{{ $oldHolidayDates }}" placeholder="YYYY-MM-DD, cách nhau dấu phẩy">
                </div>
                <div class="col-md-6">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="bday-enabled" name="conditions[birthday][enabled]" value="1" @checked(! empty($cond['birthday']['enabled']))>
                        <label class="form-check-label fw-semibold" for="bday-enabled">Ưu đãi sinh nhật khách hàng</label>
                    </div>
                    <div class="row g-2 mt-1">
                        <div class="col-6"><input class="form-control form-control-sm" type="number" min="0" max="31" name="conditions[birthday][window_days]" value="{{ $cond['birthday']['window_days'] ?? 0 }}" placeholder="± ngày"></div>
                        <div class="col-6"><input class="form-control form-control-sm" type="number" min="1" max="10" name="conditions[birthday][limit_per_year]" value="{{ $cond['birthday']['limit_per_year'] ?? 1 }}" placeholder="Lần/năm"></div>
                    </div>
                </div>

                <div class="col-md-4">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="new-cust" name="conditions[new_customer]" value="1" @checked(! empty($cond['new_customer']))>
                        <label class="form-check-label" for="new-cust">Chỉ khách hàng mới (chưa có đơn hoàn tất)</label>
                    </div>
                </div>
                <div class="col-md-8">
                    <label class="form-label small d-block">Hạng thành viên áp dụng (bỏ trống = mọi hạng)</label>
                    <div class="d-flex flex-wrap gap-2">
                        @foreach($tiers as $tier)
                            <div class="form-check form-check-inline small">
                                <input class="form-check-input" type="checkbox" name="conditions[tiers][]" value="{{ $tier->code }}" id="tier-{{ $tier->code }}" @checked(in_array($tier->code, $oldTiers, true))>
                                <label class="form-check-label" for="tier-{{ $tier->code }}">{{ $tier->name }}</label>
                            </div>
                        @endforeach
                    </div>
                </div>

                <div class="col-md-6">
                    <label class="form-label small d-block">Kênh bán hàng</label>
                    <div class="d-flex flex-wrap gap-3">
                        @foreach($channels as $chKey => $chLabel)
                            <div class="form-check small">
                                <input class="form-check-input" type="checkbox" name="conditions[channels][]" value="{{ $chKey }}" id="ch-{{ $chKey }}" @checked(in_array($chKey, $oldChannels, true))>
                                <label class="form-check-label" for="ch-{{ $chKey }}">{{ $chLabel }}</label>
                            </div>
                        @endforeach
                    </div>
                </div>
                <div class="col-md-6">
                    <label class="form-label small d-block">Chi nhánh áp dụng (bỏ trống = toàn hệ thống)</label>
                    <div class="d-flex flex-wrap gap-3">
                        @foreach($branches as $b)
                            <div class="form-check small">
                                <input class="form-check-input" type="checkbox" name="conditions[branch_ids][]" value="{{ $b->id }}" id="br-{{ $b->id }}" @checked(in_array((int) $b->id, $oldBranches, true))>
                                <label class="form-check-label" for="br-{{ $b->id }}">{{ $b->name }}</label>
                            </div>
                        @endforeach
                    </div>
                </div>

                <div class="col-12">
                    <label class="form-label small d-block">Danh mục áp dụng (bỏ trống = tất cả)</label>
                    <div class="d-flex flex-wrap gap-2">
                        @foreach($categories as $cat)
                            <div class="form-check form-check-inline small">
                                <input class="form-check-input" type="checkbox" name="conditions[category_ids][]" value="{{ $cat->id }}" id="cat-{{ $cat->id }}" @checked(in_array((int) $cat->id, $oldCategories, true))>
                                <label class="form-check-label" for="cat-{{ $cat->id }}">{{ $cat->name }}</label>
                            </div>
                        @endforeach
                    </div>
                </div>
                <div class="col-12">
                    <label class="form-label small d-block">Sản phẩm áp dụng (bỏ trống = tất cả)</label>
                    <div class="d-flex flex-wrap gap-2" style="max-height: 160px; overflow-y: auto;">
                        @foreach($products as $product)
                            <div class="form-check form-check-inline small">
                                <input class="form-check-input" type="checkbox" name="conditions[product_ids][]" value="{{ $product->id }}" id="pr-{{ $product->id }}" @checked(in_array((int) $product->id, $oldProducts, true))>
                                <label class="form-check-label" for="pr-{{ $product->id }}">{{ $product->name }}</label>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0">Ngân sách &amp; Giới hạn (E03.21–E03.23)</h2></div>
            <div class="card-body row g-3">
                <div class="col-12">
                    <label class="form-label small" for="e03-budget">Ngân sách tối đa (VND)</label>
                    <input class="form-control form-control-sm" id="e03-budget" type="number" min="1" step="1" name="budget_limit" value="{{ old('budget_limit') }}" placeholder="Không giới hạn">
                </div>
                <div class="col-12">
                    <label class="form-label small" for="e03-usage">Tổng số lượt sử dụng tối đa</label>
                    <input class="form-control form-control-sm" id="e03-usage" type="number" min="1" step="1" name="usage_limit" value="{{ old('usage_limit') }}" placeholder="Không giới hạn">
                </div>
                <div class="col-6">
                    <label class="form-label small" for="e03-per-cust">Giới hạn / khách</label>
                    <input class="form-control form-control-sm" id="e03-per-cust" type="number" min="1" step="1" name="conditions[per_customer_limit]" value="{{ $cond['per_customer_limit'] ?? '' }}" placeholder="∞">
                </div>
                <div class="col-6">
                    <label class="form-label small" for="e03-per-order">Giới hạn / đơn</label>
                    <input class="form-control form-control-sm" id="e03-per-order" type="number" min="1" step="1" name="conditions[per_order_limit]" value="{{ $cond['per_order_limit'] ?? '' }}" placeholder="1">
                </div>
                <div class="col-12">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" id="e03-stackable" name="stackable" value="1" @checked(old('stackable'))>
                        <label class="form-check-label" for="e03-stackable">Cho phép cộng dồn với ưu đãi khác</label>
                    </div>
                </div>
                <div class="col-12">
                    <label class="form-label small" for="e03-allow-stack">Mã/ID được phép cộng dồn (tùy chọn)</label>
                    <input class="form-control form-control-sm" id="e03-allow-stack" name="conditions[allow_stack_with]" value="{{ $oldAllowStack }}" placeholder="Bỏ trống = cộng dồn mọi CT stackable">
                </div>
                <div class="col-12 d-grid mt-3">
                    <button class="btn btn-primary" type="submit">Lưu bản nháp khuyến mãi</button>
                </div>
            </div>
        </div>
    </div>
</form>

<script>
(function(){
    const kindEl = document.getElementById('e03-kind');
    const bxy = document.getElementById('e03-bxy-card');
    const combo = document.getElementById('e03-combo-card');
    function sync(){
        const v = kindEl.value;
        bxy.style.display = v === 'buy_x_get_y' ? '' : 'none';
        combo.style.display = v === 'combo' ? '' : 'none';
    }
    kindEl.addEventListener('change', sync);
    sync();
})();
</script>
@endsection
