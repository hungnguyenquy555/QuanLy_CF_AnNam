@extends('layouts.metis')
@section('title', 'Phiếu thu chi · '.$shop['shop_name'])
@section('topbar', 'Phiếu thu & Phiếu chi')

@section('content')
@php
    $vnd = fn (int $amount): string => \App\Domains\Shared\MoneyService::formatVnd($amount);
    $statusBadges = [
        'draft' => 'bg-secondary-subtle text-secondary-emphasis',
        'pending_approval' => 'bg-warning-subtle text-warning-emphasis',
        'posted' => 'bg-success-subtle text-success-emphasis',
        'rejected' => 'bg-danger-subtle text-danger-emphasis',
    ];
@endphp

<x-page-header
    title="Phiếu thu, Phiếu chi & Phê duyệt"
    subtitle="Phiếu đã ghi sổ là bất biến; điều chỉnh qua chứng từ đảo/bù có lý do và dấu vết kiểm toán."
    :back="['url' => route('d08.index'), 'label' => 'Về tổng quan D08']"
>
    <a class="btn btn-outline-secondary" href="{{ route('d08.categories.index') }}">Danh mục</a>
    <a class="btn btn-outline-primary" href="{{ route('d08.summary') }}">Tổng hợp đối soát</a>
</x-page-header>

{{-- Form tạo hoặc sửa phiếu nháp --}}
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">
            @if($editingVoucher)
                Chỉnh sửa phiếu {{ $editingVoucher->voucher_code }} ({{ $editingVoucher->status_label }})
            @else
                Lập phiếu thu / phiếu chi mới
            @endif
        </h2>
        @if($editingVoucher)
            <a class="btn btn-sm btn-outline-secondary" href="{{ route('d08.vouchers.index') }}">Hủy sửa</a>
        @endif
    </div>
    <div class="card-body">
        @if($categories->isEmpty())
            <div class="alert alert-warning mb-0">
                Chưa có danh mục thu chi đang hoạt động. Vui lòng tạo danh mục tại <a href="{{ route('d08.categories.index') }}">Quản lý danh mục</a> trước khi lập phiếu.
            </div>
        @else
            <form
                method="post"
                action="{{ $editingVoucher ? route('d08.vouchers.update', $editingVoucher->id) : route('d08.vouchers.store') }}"
                enctype="multipart/form-data"
                class="row g-3"
            >
                @csrf
                @if(! $editingVoucher)
                    <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                @endif
                <div class="col-md-2">
                    <label class="form-label" for="v-direction">Loại phiếu <span class="text-danger">*</span></label>
                    <select class="form-select" id="v-direction" name="direction" required>
                        <option value="out" @selected(old('direction', $editingVoucher->direction ?? 'out') === 'out')>Phiếu chi (out)</option>
                        <option value="in" @selected(old('direction', $editingVoucher->direction ?? '') === 'in')>Phiếu thu (in)</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="v-cat">Danh mục <span class="text-danger">*</span></label>
                    <select class="form-select" id="v-cat" name="category_code" required>
                        @foreach($categories as $cat)
                            <option value="{{ $cat->code }}" @selected(old('category_code', $editingVoucher->category_code ?? '') === $cat->code)>
                                [{{ $cat->direction === 'in' ? 'Thu' : 'Chi' }}] {{ $cat->name }} ({{ $cat->code }})
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="v-amount">Số tiền (VND) <span class="text-danger">*</span></label>
                    <input class="form-control" id="v-amount" type="number" name="amount" min="1" step="1" required value="{{ old('amount', $editingVoucher->amount ?? '') }}" placeholder="500000">
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="v-fund">Quỹ tiền <span class="text-danger">*</span></label>
                    <select class="form-select" id="v-fund" name="fund" required>
                        @foreach($funds as $fKey => $fLabel)
                            <option value="{{ $fKey }}" @selected(old('fund', $editingVoucher->fund ?? 'cash') === $fKey)>{{ $fLabel }}</option>
                        @endforeach
                    </select>
                    <div class="form-text">Tiền mặt tự tính vào két của ca đang mở.</div>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="v-date">Ngày phát sinh</label>
                    <input class="form-control" id="v-date" type="date" name="occurred_at" value="{{ old('occurred_at', $editingVoucher->occurred_date ?? now()->toDateString()) }}">
                </div>

                <div class="col-md-4">
                    <label class="form-label" for="v-counterparty">Nguồn thu / Người nhận</label>
                    <input class="form-control" id="v-counterparty" name="counterparty" maxlength="120" value="{{ old('counterparty', $editingVoucher->counterparty ?? '') }}" placeholder="VD: Chủ nhà, Điện lực, NCC...">
                </div>
                <div class="col-md-8">
                    <label class="form-label" for="v-desc">Diễn giải nội dung <span class="text-danger">*</span></label>
                    <input class="form-control" id="v-desc" name="description" maxlength="255" required value="{{ old('description', $editingVoucher->description ?? '') }}" placeholder="Nội dung chi tiết khoản thu chi...">
                </div>

                <div class="col-md-2">
                    <label class="form-label small" for="v-period">Kỳ chi phí (Mặt bằng/Điện)</label>
                    <input class="form-control form-control-sm" id="v-period" name="expense_period" maxlength="30" value="{{ old('expense_period', $editingVoucher->expense_period ?? '') }}" placeholder="YYYY-MM">
                </div>
                <div class="col-md-2">
                    <label class="form-label small" for="v-invoice">Số hóa đơn</label>
                    <input class="form-control form-control-sm" id="v-invoice" name="invoice_no" maxlength="60" value="{{ old('invoice_no', $editingVoucher->invoice_no ?? '') }}" placeholder="HD-...">
                </div>
                <div class="col-md-2">
                    <label class="form-label small" for="v-campaign">Mã chiến dịch (MKT)</label>
                    <input class="form-control form-control-sm" id="v-campaign" name="campaign_code" maxlength="60" value="{{ old('campaign_code', $editingVoucher->campaign_code ?? '') }}" placeholder="CMP-...">
                </div>
                <div class="col-md-2">
                    <label class="form-label small" for="v-equip">Thiết bị (Bảo trì)</label>
                    <input class="form-control form-control-sm" id="v-equip" name="equipment_name" maxlength="120" value="{{ old('equipment_name', $editingVoucher->equipment_name ?? '') }}" placeholder="Máy pha...">
                </div>
                <div class="col-md-2">
                    <label class="form-label small" for="v-ship">Phân loại vận chuyển</label>
                    <select class="form-select form-select-sm" id="v-ship" name="shipping_scope">
                        <option value="">— Không —</option>
                        @foreach($shippingScopes as $sKey => $sLabel)
                            <option value="{{ $sKey }}" @selected(old('shipping_scope', $editingVoucher->shipping_scope ?? '') === $sKey)>{{ $sLabel }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small" for="v-reason">Lý do phát sinh</label>
                    <input class="form-control form-control-sm" id="v-reason" name="reason" maxlength="255" value="{{ old('reason', $editingVoucher->reason ?? '') }}" placeholder="Ghi rõ nếu phát sinh">
                </div>

                <div class="col-md-4">
                    <label class="form-label small" for="v-file">Đính kèm hóa đơn/chứng từ (PDF, JPG, PNG ≤ 5MB)</label>
                    <input class="form-control form-control-sm" id="v-file" type="file" name="attachment" accept=".pdf,.jpg,.jpeg,.png">
                </div>

                @if(! $editingVoucher)
                <div class="col-md-4">
                    <label class="form-label small" for="v-action">Trạng thái xử lý</label>
                    <select class="form-select form-select-sm" id="v-action" name="action">
                        <option value="draft">Lưu nháp (Chưa vào sổ quỹ)</option>
                        <option value="submit">Gửi phê duyệt (Chờ duyệt)</option>
                        <option value="auto">
                            @if($canFullManage)
                                Lưu & Ghi sổ ngay
                            @else
                                Ghi sổ nếu ≤ {{ $vnd($managerLimit) }} / Gửi duyệt nếu vượt
                            @endif
                        </option>
                    </select>
                </div>
                @endif

                <div class="col-md-4 d-flex align-items-end justify-content-end">
                    <button class="btn btn-primary" type="submit">
                        <i class="bi bi-check2-circle me-1"></i>
                        {{ $editingVoucher ? 'Cập nhật phiếu' : 'Lưu phiếu thu / chi' }}
                    </button>
                </div>
            </form>
        @endif
    </div>
</div>

{{-- Bộ lọc tra cứu D08.21 - D08.22 --}}
<div class="card">
    <div class="card-header">
        <form method="get" action="{{ route('d08.vouchers.index') }}" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small">Tìm kiếm</label>
                <input class="form-control form-control-sm" type="search" name="q" value="{{ $filters['q'] }}" placeholder="Mã phiếu, nguồn, nội dung, hóa đơn...">
            </div>
            <div class="col-md-2">
                <label class="form-label small">Danh mục</label>
                <select class="form-select form-select-sm" name="category_code">
                    <option value="">Tất cả danh mục</option>
                    @foreach($allCategories as $cat)
                        <option value="{{ $cat->code }}" @selected($filters['category_code'] === $cat->code)>{{ $cat->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-1">
                <label class="form-label small">Quỹ</label>
                <select class="form-select form-select-sm" name="fund">
                    <option value="">Tất cả</option>
                    @foreach($funds as $fKey => $fLabel)
                        <option value="{{ $fKey }}" @selected($filters['fund'] === $fKey)>{{ $fKey === 'cash' ? 'Tiền mặt' : 'Ngân hàng' }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small">Trạng thái</label>
                <select class="form-select form-select-sm" name="status">
                    <option value="">Tất cả</option>
                    @foreach($statuses as $stKey => $stLabel)
                        <option value="{{ $stKey }}" @selected($filters['status'] === $stKey)>{{ $stLabel }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small">Từ ngày ({{ $filters['date_field'] === 'paid_at' ? 'Thanh toán' : 'Phát sinh' }})</label>
                <input class="form-control form-control-sm" type="date" name="from_date" value="{{ $filters['from_date'] }}">
            </div>
            <div class="col-md-2">
                <label class="form-label small">Đến ngày</label>
                <div class="d-flex gap-1">
                    <input class="form-control form-control-sm" type="date" name="to_date" value="{{ $filters['to_date'] }}">
                    <button class="btn btn-sm btn-outline-secondary" type="submit">Lọc</button>
                </div>
            </div>
        </form>
    </div>

    @if($vouchers->isEmpty())
        <div class="card-body text-center text-muted py-5">
            <strong>Chưa có dữ liệu</strong>
            <div class="small mt-1">Không tìm thấy phiếu thu chi nào phù hợp bộ lọc hiện tại.</div>
        </div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Mã / Ngày</th>
                        <th>Danh mục / Nội dung</th>
                        <th>Quỹ / Đối tượng</th>
                        <th class="text-end">Số tiền</th>
                        <th>Trạng thái</th>
                        <th class="text-end pe-3">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($vouchers as $v)
                    <tr>
                        <td class="ps-3">
                            <div class="font-monospace fw-semibold">{{ $v->voucher_code }}</div>
                            <small class="text-muted">PS: {{ \App\Support\VnDate::show($v->occurred_date) }}</small>
                            @if($v->paid_date)
                                <div class="small text-muted">TT: {{ \App\Support\VnDate::show($v->paid_date) }}</div>
                            @endif
                        </td>
                        <td>
                            <div class="fw-semibold">{{ $v->category_name }}</div>
                            <div class="small">{{ $v->description }}</div>
                            <div class="small text-muted">
                                {{ $v->nature_label }}
                                @if($v->expense_period) · Kỳ: {{ $v->expense_period }} @endif
                                @if($v->invoice_no) · HĐ: {{ $v->invoice_no }} @endif
                                @if($v->campaign_code) · Chiến dịch: {{ $v->campaign_code }} @endif
                                @if($v->equipment_name) · TB: {{ $v->equipment_name }} @endif
                                @if($v->shipping_scope_label) · {{ $v->shipping_scope_label }} @endif
                            </div>
                            @if($v->reversal_of_code)
                                <span class="badge bg-info-subtle text-info-emphasis">Chứng từ đảo/bù cho {{ $v->reversal_of_code }}</span>
                            @endif
                            @if($v->attachment_count > 0)
                                <span class="badge text-bg-light border">{{ $v->attachment_count }} chứng từ</span>
                            @endif
                        </td>
                        <td>
                            <div>{{ $v->fund_label }}</div>
                            <small class="text-muted">{{ $v->counterparty ?: '—' }} · {{ $v->creator_name ?? 'Hệ thống' }}</small>
                        </td>
                        <td class="text-end fw-bold {{ $v->direction === 'in' ? 'text-success' : 'text-danger' }}">
                            {{ $v->direction === 'in' ? '+' : '-' }}{{ $v->amount_formatted }}
                        </td>
                        <td>
                            <span class="badge {{ $statusBadges[$v->status] ?? 'text-bg-light' }}">{{ $v->status_label }}</span>
                            @if($v->approved_by_name)
                                <div class="small text-muted">Duyệt: {{ $v->approved_by_name }}</div>
                            @endif
                        </td>
                        <td class="text-end pe-3 text-nowrap">
                            @if($v->status === 'draft')
                                <a class="btn btn-sm btn-light" href="{{ route('d08.vouchers.index', ['edit' => $v->id]) }}">Sửa</a>
                                <form method="post" action="{{ route('d08.vouchers.submit', $v->id) }}" class="d-inline">@csrf
                                    <button class="btn btn-sm btn-outline-warning" type="submit">Gửi duyệt</button>
                                </form>
                            @endif

                            @if(in_array($v->status, ['draft', 'pending_approval'], true))
                                @if($canFullManage || (! $v->is_over_manager_limit && ! in_array($v->nature, ['capital_in', 'capital_out'], true)))
                                    <form method="post" action="{{ route('d08.vouchers.post', $v->id) }}" class="d-inline">
                                        @csrf
                                        <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                        <button class="btn btn-sm btn-success" type="submit">Ghi sổ</button>
                                    </form>
                                @else
                                    <span class="badge bg-warning-subtle text-warning-emphasis">Chờ Chủ/Kế toán</span>
                                @endif
                            @endif

                            @if($v->status === 'posted')
                                <span class="badge text-bg-light border">Bất biến</span>
                                @if($canFullManage && ! $v->reversed_by_id)
                                    <button class="btn btn-sm btn-outline-danger" type="button" data-bs-toggle="collapse" data-bs-target="#rev-{{ $v->id }}">
                                        Đảo / Điều chỉnh
                                    </button>
                                @endif
                            @endif
                        </td>
                    </tr>
                    @if($v->status === 'posted' && $canFullManage && ! $v->reversed_by_id)
                    <tr class="collapse" id="rev-{{ $v->id }}">
                        <td colspan="6" class="bg-body-tertiary p-3">
                            <form method="post" action="{{ route('d08.vouchers.reverse', $v->id) }}" class="row g-2 align-items-end">
                                @csrf
                                <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                <div class="col-md-2">
                                    <label class="form-label small">Hình thức</label>
                                    <select class="form-select form-select-sm" name="mode">
                                        <option value="reverse">Đảo toàn bộ phiếu</option>
                                        <option value="adjust">Phiếu điều chỉnh bù</option>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label small">Số tiền (nếu bù)</label>
                                    <input class="form-control form-control-sm" type="number" name="amount" min="1" placeholder="Tùy chọn">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small">Lý do đảo / điều chỉnh <span class="text-danger">*</span></label>
                                    <input class="form-control form-control-sm" name="reason" required placeholder="Ghi rõ lý do lập chứng từ bù/đảo...">
                                </div>
                                <div class="col-md-2 d-grid">
                                    <button class="btn btn-sm btn-danger" type="submit">Xác nhận đảo</button>
                                </div>
                            </form>
                        </td>
                    </tr>
                    @endif
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="card-footer">{{ $vouchers->links() }}</div>
    @endif
</div>
@endsection
