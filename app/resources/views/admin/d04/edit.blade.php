@extends('layouts.metis')
@section('title', 'Chỉnh sửa Combo: '.$combo->name.' · '.$shop['shop_name'])
@section('topbar', 'Chi tiết Combo')

@section('content')
@php
    use App\Domains\Shared\MoneyService;
    $oldItems = old('items', array_map(fn ($item) => [
        'product_id' => $item->product_id,
        'product_size_id' => $item->product_size_id,
        'quantity' => $item->quantity,
    ], $combo->fixed_items));
    if ($oldItems === []) {
        $oldItems = [['product_id' => '', 'product_size_id' => '', 'quantity' => 1]];
    }
    $selectedChannels = old('channels', $combo->channels_list);
    $initialChoiceGroups = array_values((array) old('choice_groups', $combo->choice_groups_list));
    $avail = $combo->availability;
    $cost = $combo->cost_summary ?? null;
@endphp

<x-page-header
    title="Chỉnh sửa Combo: {{ $combo->name }}"
    subtitle="Mã: {{ $combo->code }} · Phiên bản hiện tại: v{{ $combo->version }} · Đổi giá hoặc thành phần sẽ tự động tăng phiên bản."
    :back="['url' => route('d04.index'), 'label' => 'Danh sách combo']"
>
    <form method="post" action="{{ route('d04.toggle-active', $combo->id) }}" class="d-inline">
        @csrf
        <button class="btn btn-outline-secondary" type="submit">
            {{ $combo->active ? 'Tạm tắt bán' : 'Kích hoạt bán' }}
        </button>
    </form>
</x-page-header>

@if(session('combo_validation_preview'))
    @php($preview = session('combo_validation_preview'))
    <div class="alert alert-info mb-4">
        <div class="fw-semibold mb-1"><i class="bi bi-receipt me-1"></i>Kết quả tách phiếu pha chế & chia doanh thu ({{ $preview['formatted_combo_total'] }})</div>
        <div class="small mb-2">
            Tổng giá lẻ: {{ $preview['formatted_total_retail'] }} · Giảm giá combo: {{ $preview['formatted_total_discount'] }}
        </div>
        <ul class="mb-0 small">
            @foreach($preview['kds_tickets'] as $t)
                <li>
                    <strong>[{{ $t['station_code'] }}]</strong> {{ $t['quantity'] }} × {{ $t['name'] }}
                    @if($t['size_name']) ({{ $t['size_name'] }}) @endif
                    — Phân bổ: <strong>{{ $t['formatted_allocated_price'] }}</strong>,
                    Giảm: {{ $t['formatted_discount_allocated'] }},
                    Hoàn 1 món: {{ $t['formatted_refund_per_unit'] }}
                    <span class="text-muted">({{ $t['note'] }})</span>
                </li>
            @endforeach
        </ul>
    </div>
@endif

<div class="row g-4">
    <div class="col-lg-8">
        <form method="post" action="{{ route('d04.update', $combo->id) }}">
            @csrf
            <input type="hidden" name="form_submitted" value="1">
            <input type="hidden" name="channels_present" value="1">

            <div class="card mb-4">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h2 class="h6 mb-0"><i class="bi bi-pencil-square me-2"></i>Thông tin & Hiệu lực</h2>
                    <span class="badge bg-info-subtle text-info-emphasis">Phiên bản v{{ $combo->version }}</span>
                </div>
                <div class="card-body row g-3">
                    <div class="col-md-7">
                        <label class="form-label" for="edit-name">Tên combo <span class="text-danger">*</span></label>
                        <input class="form-control" id="edit-name" name="name" maxlength="120" value="{{ old('name', $combo->name) }}" required>
                    </div>
                    <div class="col-md-5">
                        <label class="form-label" for="edit-code">Mã combo</label>
                        <input class="form-control" id="edit-code" name="code" maxlength="40" value="{{ old('code', $combo->code) }}">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="edit-price">Giá combo (VND) <span class="text-danger">*</span></label>
                        <input class="form-control" id="edit-price" name="price" type="number" min="0" max="100000000" step="1" value="{{ old('price', $combo->price) }}" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="edit-starts">Bắt đầu áp dụng</label>
                        <input class="form-control" id="edit-starts" name="starts_at" type="datetime-local" value="{{ old('starts_at', $combo->starts_at ? \Carbon\Carbon::parse($combo->starts_at)->format('Y-m-d\TH:i') : '') }}">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="edit-ends">Kết thúc áp dụng</label>
                        <input class="form-control" id="edit-ends" name="ends_at" type="datetime-local" value="{{ old('ends_at', $combo->ends_at ? \Carbon\Carbon::parse($combo->ends_at)->format('Y-m-d\TH:i') : '') }}">
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="edit-desc">Mô tả</label>
                        <textarea class="form-control" id="edit-desc" name="description" rows="2" maxlength="1000">{{ old('description', $combo->description) }}</textarea>
                    </div>
                    <div class="col-12">
                        <label class="form-label d-block">Kênh bán hàng áp dụng</label>
                        <div class="form-text mt-0 mb-2">“Tại bàn” gồm cả mã QR trên bàn. Món có nhiều size mà để “Mặc định” thì bán size đầu tiên đang có.</div>
                        <div class="d-flex flex-wrap gap-3">
                            @foreach($availableChannels as $chKey => $chLabel)
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="channels[]" value="{{ $chKey }}" id="edit-ch-{{ $chKey }}" @checked(in_array($chKey, (array) $selectedChannels, true))>
                                    <label class="form-check-label" for="edit-ch-{{ $chKey }}">{{ $chLabel }}</label>
                                </div>
                            @endforeach
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="edit-active" name="active" value="1" @checked(old('active', $combo->active))>
                            <label class="form-check-label" for="edit-active">Đang kích hoạt bán</label>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <input class="form-control form-control-sm" name="reason" maxlength="255" placeholder="Lý do sửa (ghi vào nhật ký)">
                    </div>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h2 class="h6 mb-0"><i class="bi bi-cup-straw me-2"></i>Thành phần cố định</h2>
                    <button type="button" class="btn btn-sm btn-outline-primary" id="d04-add-item-btn">
                        <i class="bi bi-plus-lg me-1"></i> Thêm dòng
                    </button>
                </div>
                <div class="card-body">
                    <div id="d04-fixed-items-list" class="d-flex flex-column gap-2">
                        @foreach($oldItems as $idx => $itemRow)
                            <div class="row g-2 align-items-end d04-item-row">
                                <div class="col-md-6">
                                    <label class="form-label small mb-1">Sản phẩm</label>
                                    <select class="form-select d04-product-select" name="items[{{ $idx }}][product_id]">
                                        <option value="">— Chọn sản phẩm —</option>
                                        @foreach($products as $product)
                                            <option value="{{ $product->id }}" @selected((string) ($itemRow['product_id'] ?? '') === (string) $product->id)>
                                                {{ $product->name }} ({{ MoneyService::formatVnd((int) $product->price) }})
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small mb-1">Biến thể Size</label>
                                    <select class="form-select d04-size-select" name="items[{{ $idx }}][product_size_id]">
                                        <option value="">Mặc định</option>
                                        @foreach($sizesByProduct->flatten(1) as $size)
                                            <option value="{{ $size->id }}" data-product-id="{{ $size->product_id }}" @selected((string) ($itemRow['product_size_id'] ?? '') === (string) $size->id)>
                                                {{ $size->name }} ({{ MoneyService::formatVnd((int) $size->price) }})
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label small mb-1">Số lượng</label>
                                    <input class="form-control" type="number" min="1" max="99" name="items[{{ $idx }}][quantity]" value="{{ $itemRow['quantity'] ?? 1 }}">
                                </div>
                                <div class="col-md-1 text-end">
                                    <button type="button" class="btn btn-outline-danger btn-sm d04-remove-item" title="Xóa dòng">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h2 class="h6 mb-0"><i class="bi bi-list-check me-2"></i>Nhóm món khách tự chọn</h2>
                    <button type="button" class="btn btn-sm btn-outline-primary" id="d04-add-choice-group-btn">
                        <i class="bi bi-plus-lg me-1"></i> Thêm nhóm lựa chọn
                    </button>
                </div>
                @include('admin.d04._choice-groups', ['initialChoiceGroups' => $initialChoiceGroups])
                <div class="card-footer d-flex justify-content-between">
                    <a class="btn btn-outline-secondary" href="{{ route('d04.index') }}">Quay lại</a>
                    <button class="btn btn-primary" type="submit">
                        <i class="bi bi-check2 me-1"></i> Cập nhật combo
                    </button>
                </div>
            </div>
        </form>

        @if(!empty($combo->allocation_preview['lines']))
            <div class="card mb-4">
                <div class="card-header">
                    <h2 class="h6 mb-0"><i class="bi bi-pie-chart me-2"></i>Phân bổ doanh thu & hoàn 1 món</h2>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th class="ps-3">Thành phần</th>
                                <th class="text-end">SL</th>
                                <th class="text-end">Giá lẻ</th>
                                <th class="text-end">Doanh thu phân bổ</th>
                                <th class="text-end">Giảm giá phân bổ</th>
                                <th class="text-end pe-3">Hoàn 1 món</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($combo->allocation_preview['lines'] as $line)
                                <tr>
                                    <td class="ps-3">
                                        {{ $line['name'] }}
                                        @if(!empty($line['size_name'])) <span class="text-muted">({{ $line['size_name'] }})</span> @endif
                                    </td>
                                    <td class="text-end">{{ $line['quantity'] }}</td>
                                    <td class="text-end">{{ $line['formatted_retail_price'] }}</td>
                                    <td class="text-end fw-semibold">{{ $line['formatted_allocated_price'] }}</td>
                                    <td class="text-end text-success">{{ $line['formatted_discount_allocated'] }}</td>
                                    <td class="text-end pe-3">{{ $line['formatted_refund_per_unit'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </div>

    <div class="col-lg-4">
        <div class="card mb-4">
            <div class="card-header">
                <h2 class="h6 mb-0"><i class="bi bi-shield-check me-2"></i>Trạng thái khả dụng</h2>
            </div>
            <div class="card-body small">
                <div class="mb-2">
                    <strong>Khả dụng bán:</strong>
                    @if($avail['sellable'])
                        <span class="badge bg-success-subtle text-success-emphasis">Có thể bán</span>
                    @else
                        <span class="badge bg-danger-subtle text-danger-emphasis">Không thể bán</span>
                    @endif
                </div>
                @if($avail['unavailable_reasons'] !== [])
                    <ul class="text-danger mb-2">
                        @foreach($avail['unavailable_reasons'] as $reason)
                            <li>{{ $reason }}</li>
                        @endforeach
                    </ul>
                @endif
                <div class="text-muted">Đơn hàng đã phát sinh: {{ $combo->has_order_usage ? 'Có' : 'Chưa' }}</div>
            </div>
        </div>

        @if($canViewCost)
            <div class="card mb-4 border-primary-subtle">
                <div class="card-header bg-primary-subtle text-primary-emphasis">
                    <h2 class="h6 mb-0"><i class="bi bi-cash-stack me-2"></i>Giá vốn & Lợi nhuận Combo</h2>
                </div>
                <div class="card-body small">
                    <dl class="row mb-0">
                        <dt class="col-6 text-muted">Giá bán combo</dt>
                        <dd class="col-6 text-end fw-semibold">{{ $cost['formatted_combo_price'] }}</dd>
                        <dt class="col-6 text-muted">Giá vốn ước tính</dt>
                        <dd class="col-6 text-end fw-semibold">{{ $cost['formatted_estimated_cost'] }}</dd>
                        <dt class="col-6 text-muted">Lợi nhuận gộp</dt>
                        <dd class="col-6 text-end fw-semibold text-success">{{ $cost['formatted_gross_profit'] }}</dd>
                        <dt class="col-6 text-muted">Biên lợi nhuận</dt>
                        <dd class="col-6 text-end">
                            {{ $cost['gross_margin_pct'] !== null ? $cost['gross_margin_pct'].'%' : 'Chưa có dữ liệu' }}
                        </dd>
                    </dl>
                </div>
            </div>
        @endif

        <div class="card mb-4">
            <div class="card-header">
                <h2 class="h6 mb-0"><i class="bi bi-trash3 me-2"></i>Vòng đời & Xóa combo</h2>
            </div>
            <div class="card-body small">
                @if($combo->can_hard_delete)
                    <p class="text-muted">Combo đang ở trạng thái nháp và chưa từng phát sinh đơn hoặc kích hoạt, có thể xóa cứng.</p>
                    <form method="post" action="{{ route('d04.destroy', $combo->id) }}">
                        @csrf
                        <button class="btn btn-outline-danger btn-sm w-100" type="submit">Xóa combo nháp</button>
                    </form>
                @else
                    <div class="alert alert-warning mb-0">
                        Không thể xóa cứng combo đang bật hoặc đã phát sinh đơn/lịch sử kiểm toán. Vui lòng dùng nút <strong>Tạm tắt bán</strong>.
                    </div>
                @endif
            </div>
        </div>

        <div class="card">
            <div class="card-header">
                <h2 class="h6 mb-0"><i class="bi bi-clock-history me-2"></i>Nhật ký thao tác</h2>
            </div>
            <div class="card-body small">
                @if($combo->audit_logs->isEmpty())
                    <div class="text-muted">Chưa có dữ liệu</div>
                @else
                    <ul class="list-unstyled mb-0 d-flex flex-column gap-2">
                        @foreach($combo->audit_logs as $log)
                            <li class="border-bottom pb-2">
                                <div class="fw-semibold">{{ \App\Domains\System\Services\F04_Audit\AuditNames::action($log->action) }}</div>
                                <div class="text-muted">
                                    {{ $log->actor_name ?? 'Hệ thống' }} · {{ \Carbon\Carbon::parse($log->created_at)->format('d/m/Y H:i') }}
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>
    </div>
</div>

<template id="d04-fixed-item-template">
    <div class="row g-2 align-items-end d04-item-row">
        <div class="col-md-6">
            <label class="form-label small mb-1">Sản phẩm</label>
            <select class="form-select d04-product-select" name="items[__I__][product_id]">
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
            <select class="form-select d04-size-select" name="items[__I__][product_size_id]">
                <option value="">Mặc định</option>
                @foreach($sizesByProduct->flatten(1) as $size)
                    <option value="{{ $size->id }}" data-product-id="{{ $size->product_id }}">
                        {{ $size->name }} ({{ MoneyService::formatVnd((int) $size->price) }})
                    </option>
                @endforeach
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label small mb-1">Số lượng</label>
            <input class="form-control" type="number" min="1" max="99" name="items[__I__][quantity]" value="1">
        </div>
        <div class="col-md-1 text-end">
            <button type="button" class="btn btn-outline-danger btn-sm d04-remove-item" title="Xóa dòng">
                <i class="bi bi-trash"></i>
            </button>
        </div>
    </div>
</template>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const container = document.getElementById('d04-fixed-items-list');
    const addBtn = document.getElementById('d04-add-item-btn');
    const tpl = document.getElementById('d04-fixed-item-template');
    if (!container || !addBtn || !tpl) return;

    let nextIndex = container.querySelectorAll('.d04-item-row').length;

    const filterSizes = (row) => {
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

    const wireRow = (row) => {
        filterSizes(row);
        row.querySelector('.d04-product-select')?.addEventListener('change', () => filterSizes(row));
        row.querySelector('.d04-remove-item')?.addEventListener('click', () => {
            row.remove();
        });
    };

    container.querySelectorAll('.d04-item-row').forEach(wireRow);

    addBtn.addEventListener('click', () => {
        const wrapper = document.createElement('div');
        wrapper.innerHTML = tpl.innerHTML.replaceAll('__I__', String(nextIndex++)).trim();
        const row = wrapper.firstElementChild;
        if (!row) return;
        container.appendChild(row);
        wireRow(row);
    });
});
</script>
@endsection
