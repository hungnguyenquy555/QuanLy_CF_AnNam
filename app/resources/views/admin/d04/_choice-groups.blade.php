@php
    use App\Domains\Shared\MoneyService;
    $allSizes = $sizesByProduct->flatten(1);
    $groups = array_values((array) ($initialChoiceGroups ?? []));
@endphp

<div class="card-body">
    <div id="d04-choice-groups-empty" class="text-center text-muted small py-3 border rounded bg-light-subtle {{ $groups !== [] ? 'd-none' : '' }}">
        Chưa có nhóm món tự chọn. Bấm <strong>Thêm nhóm lựa chọn</strong> nếu muốn khách tự chọn món trong combo.
    </div>

    <div id="d04-choice-groups-list" class="d-flex flex-column gap-3">
        @foreach($groups as $gIdx => $group)
            @php
                $group = (array) $group;
                $options = array_values((array) ($group['options'] ?? [['product_id' => '', 'product_size_id' => '', 'extra_price' => 0]]));
                if ($options === []) {
                    $options = [['product_id' => '', 'product_size_id' => '', 'extra_price' => 0]];
                }
            @endphp
            <div class="border rounded p-3 d04-choice-group" data-group-index="{{ $gIdx }}">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <div class="fw-semibold small text-muted">Nhóm lựa chọn</div>
                    <button type="button" class="btn btn-outline-danger btn-sm d04-remove-choice-group">
                        <i class="bi bi-trash me-1"></i> Xóa nhóm
                    </button>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-md-5">
                        <label class="form-label small mb-1">Tên nhóm <span class="text-danger">*</span></label>
                        <input class="form-control form-control-sm" type="text" maxlength="80" name="choice_groups[{{ $gIdx }}][name]" value="{{ $group['name'] ?? '' }}" required placeholder="Ví dụ: Chọn đồ uống">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small mb-1">Mã nhóm</label>
                        <input class="form-control form-control-sm" type="text" maxlength="40" name="choice_groups[{{ $gIdx }}][code]" value="{{ $group['code'] ?? '' }}" placeholder="Tự tạo nếu để trống">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small mb-1">Chọn tối thiểu</label>
                        <input class="form-control form-control-sm" type="number" min="0" max="20" step="1" name="choice_groups[{{ $gIdx }}][min_select]" value="{{ $group['min_select'] ?? 1 }}">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small mb-1">Chọn tối đa</label>
                        <input class="form-control form-control-sm" type="number" min="1" max="20" step="1" name="choice_groups[{{ $gIdx }}][max_select]" value="{{ $group['max_select'] ?? 1 }}">
                    </div>
                </div>

                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="small fw-semibold">Các món trong nhóm</span>
                    <button type="button" class="btn btn-sm btn-outline-primary d04-add-choice-option">
                        <i class="bi bi-plus-lg me-1"></i> Thêm món vào nhóm
                    </button>
                </div>

                <div class="d04-choice-options-list d-flex flex-column gap-2">
                    @foreach($options as $oIdx => $opt)
                        @php($opt = (array) $opt)
                        <div class="row g-2 align-items-end d04-choice-option-row">
                            <div class="col-md-5">
                                <label class="form-label small mb-1">Sản phẩm <span class="text-danger">*</span></label>
                                <select class="form-select form-select-sm d04-product-select" name="choice_groups[{{ $gIdx }}][options][{{ $oIdx }}][product_id]" required>
                                    <option value="">— Chọn sản phẩm —</option>
                                    @foreach($products as $product)
                                        <option value="{{ $product->id }}" @selected((string) ($opt['product_id'] ?? '') === (string) $product->id)>
                                            {{ $product->name }} ({{ MoneyService::formatVnd((int) $product->price) }})
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small mb-1">Biến thể Size</label>
                                <select class="form-select form-select-sm d04-size-select" name="choice_groups[{{ $gIdx }}][options][{{ $oIdx }}][product_size_id]">
                                    <option value="">Mặc định</option>
                                    @foreach($allSizes as $size)
                                        <option value="{{ $size->id }}" data-product-id="{{ $size->product_id }}" @selected((string) ($opt['product_size_id'] ?? '') === (string) $size->id)>
                                            {{ $size->name }} ({{ MoneyService::formatVnd((int) $size->price) }})
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small mb-1">Phụ thu (VND)</label>
                                <input class="form-control form-control-sm" type="number" min="0" max="100000000" step="1" name="choice_groups[{{ $gIdx }}][options][{{ $oIdx }}][extra_price]" value="{{ $opt['extra_price'] ?? 0 }}">
                            </div>
                            <div class="col-md-1 text-end">
                                <button type="button" class="btn btn-outline-danger btn-sm d04-remove-choice-option" title="Xóa món">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        @endforeach
    </div>

    <div class="form-text mt-2">Phụ thu là số nguyên VND. Xóa toàn bộ nhóm để tắt lựa chọn tự chọn của combo.</div>
</div>

<template id="d04-choice-option-template">
    <div class="row g-2 align-items-end d04-choice-option-row">
        <div class="col-md-5">
            <label class="form-label small mb-1">Sản phẩm <span class="text-danger">*</span></label>
            <select class="form-select form-select-sm d04-product-select" name="choice_groups[__G__][options][__O__][product_id]" required>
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
            <select class="form-select form-select-sm d04-size-select" name="choice_groups[__G__][options][__O__][product_size_id]">
                <option value="">Mặc định</option>
                @foreach($allSizes as $size)
                    <option value="{{ $size->id }}" data-product-id="{{ $size->product_id }}">
                        {{ $size->name }} ({{ MoneyService::formatVnd((int) $size->price) }})
                    </option>
                @endforeach
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small mb-1">Phụ thu (VND)</label>
            <input class="form-control form-control-sm" type="number" min="0" max="100000000" step="1" name="choice_groups[__G__][options][__O__][extra_price]" value="0">
        </div>
        <div class="col-md-1 text-end">
            <button type="button" class="btn btn-outline-danger btn-sm d04-remove-choice-option" title="Xóa món">
                <i class="bi bi-trash"></i>
            </button>
        </div>
    </div>
</template>

<template id="d04-choice-group-template">
    <div class="border rounded p-3 d04-choice-group" data-group-index="__G__">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <div class="fw-semibold small text-muted">Nhóm lựa chọn</div>
            <button type="button" class="btn btn-outline-danger btn-sm d04-remove-choice-group">
                <i class="bi bi-trash me-1"></i> Xóa nhóm
            </button>
        </div>
        <div class="row g-2 mb-3">
            <div class="col-md-5">
                <label class="form-label small mb-1">Tên nhóm <span class="text-danger">*</span></label>
                <input class="form-control form-control-sm" type="text" maxlength="80" name="choice_groups[__G__][name]" value="" required placeholder="Ví dụ: Chọn đồ uống">
            </div>
            <div class="col-md-3">
                <label class="form-label small mb-1">Mã nhóm</label>
                <input class="form-control form-control-sm" type="text" maxlength="40" name="choice_groups[__G__][code]" value="" placeholder="Tự tạo nếu để trống">
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1">Chọn tối thiểu</label>
                <input class="form-control form-control-sm" type="number" min="0" max="20" step="1" name="choice_groups[__G__][min_select]" value="1">
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1">Chọn tối đa</label>
                <input class="form-control form-control-sm" type="number" min="1" max="20" step="1" name="choice_groups[__G__][max_select]" value="1">
            </div>
        </div>

        <div class="d-flex justify-content-between align-items-center mb-2">
            <span class="small fw-semibold">Các món trong nhóm</span>
            <button type="button" class="btn btn-sm btn-outline-primary d04-add-choice-option">
                <i class="bi bi-plus-lg me-1"></i> Thêm món vào nhóm
            </button>
        </div>

        <div class="d04-choice-options-list d-flex flex-column gap-2"></div>
    </div>
</template>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const groupsList = document.getElementById('d04-choice-groups-list');
    const emptyState = document.getElementById('d04-choice-groups-empty');
    const addGroupBtn = document.getElementById('d04-add-choice-group-btn');
    const groupTpl = document.getElementById('d04-choice-group-template');
    const optionTpl = document.getElementById('d04-choice-option-template');
    if (!groupsList || !addGroupBtn || !groupTpl || !optionTpl) return;

    let nextGroupIdx = groupsList.querySelectorAll('.d04-choice-group').length;

    const filterOptionSizes = (row) => {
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

    const syncEmpty = () => {
        if (!emptyState) return;
        emptyState.classList.toggle('d-none', groupsList.querySelectorAll('.d04-choice-group').length > 0);
    };

    const wireOptionRow = (row, optionsList) => {
        filterOptionSizes(row);
        row.querySelector('.d04-product-select')?.addEventListener('change', () => filterOptionSizes(row));
        row.querySelector('.d04-remove-choice-option')?.addEventListener('click', () => {
            if (optionsList.querySelectorAll('.d04-choice-option-row').length > 1) {
                row.remove();
            }
        });
    };

    const appendOption = (groupEl) => {
        const optionsList = groupEl.querySelector('.d04-choice-options-list');
        if (!optionsList) return;
        const gIdx = groupEl.dataset.groupIndex || '0';
        const oIdx = Number(groupEl.dataset.nextOptionIndex || optionsList.querySelectorAll('.d04-choice-option-row').length);
        groupEl.dataset.nextOptionIndex = String(oIdx + 1);
        const wrapper = document.createElement('div');
        wrapper.innerHTML = optionTpl.innerHTML.replaceAll('__G__', gIdx).replaceAll('__O__', String(oIdx)).trim();
        const row = wrapper.firstElementChild;
        if (!row) return;
        optionsList.appendChild(row);
        wireOptionRow(row, optionsList);
    };

    const wireGroup = (groupEl) => {
        const optionsList = groupEl.querySelector('.d04-choice-options-list');
        if (!optionsList) return;
        if (!groupEl.dataset.nextOptionIndex) {
            groupEl.dataset.nextOptionIndex = String(optionsList.querySelectorAll('.d04-choice-option-row').length);
        }
        optionsList.querySelectorAll('.d04-choice-option-row').forEach((row) => wireOptionRow(row, optionsList));
        groupEl.querySelector('.d04-add-choice-option')?.addEventListener('click', () => appendOption(groupEl));
        groupEl.querySelector('.d04-remove-choice-group')?.addEventListener('click', () => {
            groupEl.remove();
            syncEmpty();
        });
    };

    groupsList.querySelectorAll('.d04-choice-group').forEach(wireGroup);

    addGroupBtn.addEventListener('click', () => {
        const gIdx = String(nextGroupIdx++);
        const wrapper = document.createElement('div');
        wrapper.innerHTML = groupTpl.innerHTML.replaceAll('__G__', gIdx).trim();
        const groupEl = wrapper.firstElementChild;
        if (!groupEl) return;
        groupEl.dataset.groupIndex = gIdx;
        groupEl.dataset.nextOptionIndex = '0';
        groupsList.appendChild(groupEl);
        appendOption(groupEl);
        wireGroup(groupEl);
        syncEmpty();
    });

    syncEmpty();
});
</script>
