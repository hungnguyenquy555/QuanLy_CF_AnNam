@extends('layouts.metis')
@section('title', $supplier->code.' · '.$supplier->name.' · '.$shop['shop_name'])
@section('topbar', 'Chi tiết nhà cung cấp · '.$supplier->code)
@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h4 mb-1">
            {{ $supplier->code }} · {{ $supplier->name }}
            <span class="badge {{ $supplier->active ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' }} fs-6">
                {{ $supplier->active ? 'Đang hợp tác' : 'Ngừng hợp tác' }}
            </span>
        </h1>
        <p class="text-muted small mb-0">
            @if($supplier->tax_code)MST: {{ $supplier->tax_code }} · @endif
            {{ $supplier->address ?: 'Chưa cập nhật địa chỉ' }}
        </p>
    </div>
    @if($access['manage'])
        <div class="d-flex flex-wrap gap-2">
            @if($supplier->active)
                <form method="post" action="{{ route('c05.deactivate', $supplier->id) }}">
                    @csrf
                    <button class="btn btn-sm btn-outline-warning" type="submit">Ngừng hợp tác</button>
                </form>
            @else
                <form method="post" action="{{ route('c05.activate', $supplier->id) }}">
                    @csrf
                    <button class="btn btn-sm btn-outline-success" type="submit">Kích hoạt hợp tác lại</button>
                </form>
            @endif
            @if(! $has_history)
                <form method="post" action="{{ route('c05.destroy', $supplier->id) }}" onsubmit="return confirm('Xóa nhà cung cấp chưa phát sinh chứng từ này?');">
                    @csrf
                    <button class="btn btn-sm btn-outline-danger" type="submit">Xóa NCC</button>
                </form>
            @endif
        </div>
    @endif
</div>

@include('ops.c05._nav')

{{-- Hồ sơ cơ bản (C05.02) --}}
<div class="row g-4 mb-4">
    <div class="col-lg-7">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Thông tin nhà cung cấp</h2></div>
            <div class="card-body">
                @if($access['manage'])
                    <form method="post" action="{{ route('c05.update', $supplier->id) }}" class="row g-3">
                        @csrf
                        <div class="col-md-4"><label class="form-label w-100">Mã NCC<input class="form-control" name="code" value="{{ $supplier->code }}" required maxlength="30"></label></div>
                        <div class="col-md-8"><label class="form-label w-100">Tên NCC<input class="form-control" name="name" value="{{ $supplier->name }}" required maxlength="120"></label></div>
                        <div class="col-md-4"><label class="form-label w-100">Điện thoại<input class="form-control" name="phone" value="{{ $supplier->phone }}" maxlength="25"></label></div>
                        <div class="col-md-4"><label class="form-label w-100">Email<input class="form-control" type="email" name="email" value="{{ $supplier->email }}" maxlength="160"></label></div>
                        <div class="col-md-4"><label class="form-label w-100">Mã số thuế<input class="form-control" name="tax_code" value="{{ $supplier->tax_code }}" maxlength="30"></label></div>
                        <div class="col-12"><label class="form-label w-100">Địa chỉ<input class="form-control" name="address" value="{{ $supplier->address }}" maxlength="255"></label></div>
                        <div class="col-12"><label class="form-label w-100">Ghi chú<textarea class="form-control" name="note" rows="2" maxlength="2000">{{ $supplier->note }}</textarea></label></div>
                        <div class="col-12"><button class="btn btn-primary btn-sm" type="submit">Lưu thay đổi</button></div>
                    </form>
                @else
                    <dl class="row mb-0 small">
                        <dt class="col-sm-4">Mã nhà cung cấp</dt><dd class="col-sm-8">{{ $supplier->code }}</dd>
                        <dt class="col-sm-4">Điện thoại</dt><dd class="col-sm-8">{{ $supplier->phone ?: 'Chưa cập nhật' }}</dd>
                        <dt class="col-sm-4">Email</dt><dd class="col-sm-8">{{ $supplier->email ?: 'Chưa cập nhật' }}</dd>
                        <dt class="col-sm-4">Mã số thuế</dt><dd class="col-sm-8">{{ $supplier->tax_code ?: 'Chưa cập nhật' }}</dd>
                        <dt class="col-sm-4">Địa chỉ</dt><dd class="col-sm-8">{{ $supplier->address ?: 'Chưa cập nhật' }}</dd>
                        <dt class="col-sm-4">Ghi chú</dt><dd class="col-sm-8">{{ $supplier->note ?: 'Không có' }}</dd>
                    </dl>
                @endif
            </div>
        </div>
    </div>

    {{-- Đầu mối liên hệ (C05.04) --}}
    <div class="col-lg-5">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Đầu mối liên hệ</h2></div>
            <div class="card-body">
                @forelse($contacts as $contact)
                    <div class="border rounded p-2 mb-2 d-flex justify-content-between align-items-start gap-2">
                        <div class="small">
                            <div class="fw-semibold">
                                {{ $contact['name'] }}
                                @if(! empty($contact['is_primary']))<span class="badge bg-primary-subtle text-primary-emphasis ms-1">Chính</span>@endif
                            </div>
                            @if(! empty($contact['role']))<div class="text-muted">{{ $contact['role'] }}</div>@endif
                            <div>{{ $contact['phone'] ?: '—' }} · {{ $contact['email'] ?: '—' }}</div>
                        </div>
                        @if($access['manage'])
                            <form method="post" action="{{ route('c05.contacts.destroy', [$supplier->id, $contact['id']]) }}">
                                @csrf
                                <button class="btn btn-sm btn-outline-danger" type="submit" title="Xóa đầu mối"><i class="bi bi-trash"></i></button>
                            </form>
                        @endif
                    </div>
                @empty
                    <p class="text-muted small mb-3">Chưa có dữ liệu</p>
                @endforelse

                @if($access['manage'])
                    <form method="post" action="{{ route('c05.contacts.store', $supplier->id) }}" class="row g-2 border-top pt-3 mt-2">
                        @csrf
                        <div class="col-6"><input class="form-control form-control-sm" name="name" placeholder="Họ tên đầu mối *" required></div>
                        <div class="col-6"><input class="form-control form-control-sm" name="role" placeholder="Chức vụ / bộ phận"></div>
                        <div class="col-6"><input class="form-control form-control-sm" name="phone" placeholder="Điện thoại"></div>
                        <div class="col-6"><input class="form-control form-control-sm" type="email" name="email" placeholder="Email"></div>
                        <div class="col-8"><div class="form-check"><input class="form-check-input" type="checkbox" name="is_primary" value="1" id="c05_primary"><label class="form-check-label small" for="c05_primary">Đầu mối chính</label></div></div>
                        <div class="col-4 text-end"><button class="btn btn-sm btn-outline-primary" type="submit">Thêm</button></div>
                    </form>
                @endif
            </div>
        </div>
    </div>
</div>

{{-- Thông tin ngân hàng & Điều khoản công nợ (CHỈ owner / accountant) --}}
@if($access['finance'])
<div class="row g-4 mb-4">
    <div class="col-lg-6">
        <div class="card h-100 border-warning-subtle">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-shield-lock me-1"></i>Thông tin ngân hàng (được bảo vệ)</h2></div>
            <div class="card-body">
                @if($bank)
                    <dl class="row small mb-3">
                        <dt class="col-sm-4">Ngân hàng</dt><dd class="col-sm-8 fw-semibold">{{ $bank['bank_name'] }}</dd>
                        <dt class="col-sm-4">Số tài khoản</dt><dd class="col-sm-8 font-monospace">{{ $bank['account_number'] }}</dd>
                        <dt class="col-sm-4">Chủ tài khoản</dt><dd class="col-sm-8">{{ $bank['account_holder'] }}</dd>
                        <dt class="col-sm-4">Chi nhánh</dt><dd class="col-sm-8">{{ $bank['branch'] ?: '—' }}</dd>
                    </dl>
                @else
                    <p class="text-muted small mb-3">Chưa có dữ liệu</p>
                @endif

                @if($access['payment'])
                    <form method="post" action="{{ route('c05.bank.update', $supplier->id) }}" class="row g-2 border-top pt-3">
                        @csrf
                        <div class="col-md-6"><input class="form-control form-control-sm" name="bank_name" value="{{ $bank['bank_name'] ?? '' }}" placeholder="Tên ngân hàng *" required></div>
                        <div class="col-md-6"><input class="form-control form-control-sm" name="account_number" value="{{ $bank['account_number'] ?? '' }}" placeholder="Số tài khoản *" required></div>
                        <div class="col-md-6"><input class="form-control form-control-sm" name="account_holder" value="{{ $bank['account_holder'] ?? '' }}" placeholder="Chủ tài khoản *" required></div>
                        <div class="col-md-6"><input class="form-control form-control-sm" name="branch" value="{{ $bank['branch'] ?? '' }}" placeholder="Chi nhánh"></div>
                        <div class="col-12"><button class="btn btn-sm btn-outline-primary" type="submit">Lưu thông tin ngân hàng</button></div>
                    </form>
                @endif
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card h-100 border-warning-subtle">
            <div class="card-header"><h2 class="h6 mb-0">Công nợ &amp; điều khoản thanh toán</h2></div>
            <div class="card-body">
                <div class="row g-2 mb-3 text-center">
                    <div class="col-4"><div class="border rounded p-2"><div class="small text-muted">Nhập ròng</div><div class="fw-bold">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $balance['net_purchased']) }}</div></div></div>
                    <div class="col-4"><div class="border rounded p-2"><div class="small text-muted">Đã thanh toán</div><div class="fw-bold">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $balance['net_paid']) }}</div></div></div>
                    <div class="col-4"><div class="border rounded p-2"><div class="small text-muted">Dư nợ hiện tại</div><div class="fw-bold text-danger">{{ $balance['balance_formatted'] }}</div></div></div>
                </div>
                @if($access['payment'])
                    <form method="post" action="{{ route('c05.terms.update', $supplier->id) }}" class="row g-2 border-top pt-3">
                        @csrf
                        <div class="col-md-4"><label class="form-label small w-100">Hạn trả (ngày)<input class="form-control form-control-sm" type="number" min="0" max="365" name="term_days" value="{{ $payment_terms['term_days'] ?? 0 }}" required></label></div>
                        <div class="col-md-4"><label class="form-label small w-100">Cảnh báo trước (ngày)<input class="form-control form-control-sm" type="number" min="1" max="90" name="due_warning_days" value="{{ $payment_terms['due_warning_days'] ?? 3 }}"></label></div>
                        <div class="col-md-4"><label class="form-label small w-100">Hạn mức nợ (VND)<input class="form-control form-control-sm" type="number" min="0" name="credit_limit" value="{{ $payment_terms['credit_limit'] ?? '' }}"></label></div>
                        <div class="col-12"><input class="form-control form-control-sm" name="description" value="{{ $payment_terms['description'] ?? '' }}" placeholder="Mô tả điều khoản thanh toán (VD: Net 15, đối chiếu cuối tháng)"></div>
                        <div class="col-12"><button class="btn btn-sm btn-outline-primary" type="submit">Lưu điều khoản thanh toán</button></div>
                    </form>
                @endif
            </div>
        </div>
    </div>
</div>
@endif

{{-- Danh sách nguyên liệu cung cấp (C05.05) --}}
<div class="card mb-4">
    <div class="card-header"><h2 class="h6 mb-0">Danh mục nguyên liệu cung cấp (mã hàng NCC)</h2></div>
    <div class="card-body">
        @if($access['manage'])
            <form method="post" action="{{ route('c05.ingredients.store', $supplier->id) }}" class="row g-2 mb-3">
                @csrf
                <div class="col-md-3">
                    <select class="form-select form-select-sm" name="ingredient_id" required>
                        <option value="">Chọn nguyên liệu...</option>
                        @foreach($allIngredients as $ing)
                            <option value="{{ $ing->id }}">{{ $ing->name }} ({{ $ing->unit }})</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2"><input class="form-control form-control-sm" name="supplier_sku" placeholder="Mã hàng NCC *" required maxlength="60"></div>
                <div class="col-md-2"><input class="form-control form-control-sm" name="purchase_unit" placeholder="Đơn vị mua (VD: kg)" maxlength="20"></div>
                <div class="col-md-2"><input class="form-control form-control-sm" type="number" step="0.001" min="0.001" name="conversion_factor" placeholder="Hệ số quy đổi"></div>
                <div class="col-md-1"><input class="form-control form-control-sm" type="number" min="0" name="lead_time_days" placeholder="Ngày giao"></div>
                <div class="col-md-2"><button class="btn btn-sm btn-primary w-100" type="submit">Gắn nguyên liệu</button></div>
            </form>
        @endif
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th>Nguyên liệu nội bộ</th>
                        <th>Mã hàng NCC</th>
                        <th>Đơn vị mua / Quy đổi</th>
                        <th>Thời gian giao</th>
                        @if($access['manage'])<th class="text-end">Thao tác</th>@endif
                    </tr>
                </thead>
                <tbody>
                    @forelse($linked_ingredients as $item)
                        <tr>
                            <td class="fw-semibold">{{ $item['ingredient_name'] }} <span class="text-muted small">({{ $item['base_unit'] }})</span></td>
                            <td><code>{{ $item['supplier_sku'] }}</code></td>
                            <td>
                                @if($item['purchase_unit'] && $item['conversion_factor'])
                                    1 {{ $item['purchase_unit'] }} = {{ $item['conversion_factor'] }} {{ $item['base_unit'] }}
                                @else
                                    Theo đơn vị cơ sở ({{ $item['base_unit'] }})
                                @endif
                            </td>
                            <td>{{ $item['lead_time_days'] !== null ? $item['lead_time_days'].' ngày' : '—' }}</td>
                            @if($access['manage'])
                                <td class="text-end">
                                    <form method="post" action="{{ route('c05.ingredients.destroy', [$supplier->id, $item['ingredient_id']]) }}">
                                        @csrf
                                        <button class="btn btn-sm btn-outline-danger" type="submit">Gỡ</button>
                                    </form>
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="{{ $access['manage'] ? 5 : 4 }}" class="text-center text-muted py-3">Chưa có dữ liệu</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

{{-- Bảng giá & Lịch sử thay đổi giá (C05.06, C05.07) --}}
<div class="card mb-4">
    <div class="card-header"><h2 class="h6 mb-0">Bảng giá nhập hàng &amp; lịch sử thay đổi giá</h2></div>
    <div class="card-body">
        @if($access['manage'] && $supplier->active)
            <form method="post" action="{{ route('c05.quotes.store') }}" class="row g-2 mb-3">
                @csrf
                <input type="hidden" name="supplier_id" value="{{ $supplier->id }}">
                <div class="col-md-3">
                    <select class="form-select form-select-sm" name="ingredient_id" required>
                        <option value="">Chọn nguyên liệu...</option>
                        @foreach($allIngredients as $ing)
                            <option value="{{ $ing->id }}">{{ $ing->name }} ({{ $ing->unit }})</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2"><input class="form-control form-control-sm" type="number" step="0.001" min="0.001" name="quantity" placeholder="Số lượng *" required></div>
                <div class="col-md-2"><input class="form-control form-control-sm" name="purchase_unit" placeholder="ĐV mua (tùy chọn)"></div>
                <div class="col-md-2"><input class="form-control form-control-sm" type="number" step="0.001" min="0.001" name="conversion_factor" placeholder="Hệ số quy đổi"></div>
                <div class="col-md-3"><input class="form-control form-control-sm" type="number" min="0" step="1" name="total_cost" placeholder="Tổng tiền (VND) *" required></div>
                <div class="col-md-3"><input class="form-control form-control-sm" type="date" name="effective_from" value="{{ now()->toDateString() }}" title="Hiệu lực từ"></div>
                <div class="col-md-3"><input class="form-control form-control-sm" type="date" name="effective_to" title="Hiệu lực đến"></div>
                <div class="col-md-4"><input class="form-control form-control-sm" name="note" placeholder="Ghi chú báo giá"></div>
                <div class="col-md-2"><button class="btn btn-sm btn-primary w-100" type="submit">Thêm báo giá</button></div>
            </form>
        @endif
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th>Nguyên liệu</th>
                        <th>Quy cách báo giá</th>
                        <th class="text-end">Đơn giá / ĐV cơ sở</th>
                        <th class="text-end">Biến động</th>
                        <th>Hiệu lực</th>
                        <th>Ngày báo / Người cập nhật</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($quotes as $q)
                        <tr>
                            <td class="fw-semibold">{{ $q['ingredient_name'] }}</td>
                            <td>{{ $q['input_quantity'] }} {{ $q['purchase_unit'] }} · {{ $q['total_cost_formatted'] }}</td>
                            <td class="text-end fw-semibold">{{ $q['unit_price_formatted'] }} ₫/{{ $q['base_unit'] }}</td>
                            <td class="text-end small">
                                @if($q['price_change_amount'] !== null)
                                    {{ bccomp($q['price_change_amount'], '0', 2) > 0 ? '+' : '' }}{{ $q['price_change_amount'] }} ₫
                                    @if($q['price_change_percent'] !== null) ({{ $q['price_change_percent'] }}%)@endif
                                @else
                                    <span class="text-muted">Báo giá đầu</span>
                                @endif
                            </td>
                            <td class="small">{{ $q['effective_from'] }} → {{ $q['effective_to'] ?: 'Không giới hạn' }}</td>
                            <td class="small">{{ \App\Support\VnDate::show($q['quoted_at']) }} · {{ $q['quoted_by_name'] }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-center text-muted py-3">Chưa có dữ liệu</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

{{-- Lịch sử nhập hàng (C05.08) --}}
<div class="row g-4 mb-4">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Đơn đặt hàng NCC</h2></div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Mã đơn</th>
                            <th>Trạng thái</th>
                            <th>Số dòng</th>
                            @if($access['finance'])<th class="text-end">Tổng giá trị</th><th>Hạn trả</th>@endif
                            <th>Ngày tạo</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($purchase_orders as $po)
                            <tr>
                                <td>#{{ $po['id'] }}</td>
                                <td><span class="badge bg-secondary-subtle text-secondary-emphasis">{{ \App\Domains\Operations\Services\C06_Purchase\PurchaseOrderService::STATUS_LABELS[$po['status']] ?? $po['status'] }}</span></td>
                                <td>{{ $po['line_count'] }}</td>
                                @if($access['finance'])
                                    <td class="text-end">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $po['total_cost']) }}</td>
                                    <td>{{ \App\Support\VnDate::show($po['due_on']) }}</td>
                                @endif
                                <td class="small">{{ \App\Support\VnDate::show($po['created_at']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="{{ $access['finance'] ? 6 : 4 }}" class="text-center text-muted py-3">Chưa có dữ liệu</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Phiếu nhập / trả hàng kho</h2></div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Phiếu</th>
                            <th>Loại</th>
                            <th>Kho</th>
                            <th>Trạng thái</th>
                            @if($access['finance'])<th class="text-end">Giá trị</th>@endif
                            <th>Ngày ghi sổ</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($stock_documents as $sd)
                            <tr>
                                <td>#{{ $sd['id'] }}</td>
                                <td>{{ $sd['kind'] === 'receipt' ? 'Nhập kho' : 'Trả hàng NCC' }}</td>
                                <td>{{ $sd['warehouse_name'] }}</td>
                                <td><span class="badge bg-secondary-subtle text-secondary-emphasis">{{ ['draft' => 'Nháp', 'posted' => 'Đã ghi sổ', 'reversed' => 'Đã đảo', 'cancelled' => 'Đã hủy'][$sd['status']] ?? $sd['status'] }}</span></td>
                                @if($access['finance'])
                                    <td class="text-end">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $sd['total_cost']) }}</td>
                                @endif
                                <td class="small">{{ \App\Support\VnDate::show($sd['posted_at'] ?: $sd['created_at']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="{{ $access['finance'] ? 6 : 5 }}" class="text-center text-muted py-3">Chưa có dữ liệu</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

{{-- Thanh toán NCC (CHỈ owner / accountant) --}}
@if($access['finance'])
<div class="card mb-4 border-warning-subtle">
    <div class="card-header"><h2 class="h6 mb-0">Lịch sử thanh toán công nợ NCC</h2></div>
    <div class="card-body">
        @if($access['payment'])
            <form method="post" action="{{ route('c05.payments.store') }}" class="row g-2 mb-3">
                @csrf
                <input type="hidden" name="supplier_id" value="{{ $supplier->id }}">
                <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <div class="col-md-2">
                    <select class="form-select form-select-sm" name="direction">
                        <option value="out">Thanh toán nợ</option>
                        <option value="in">Nhận hoàn tiền</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <select class="form-select form-select-sm" name="method">
                        <option value="transfer">Chuyển khoản</option>
                        <option value="cash">Tiền mặt (ca)</option>
                    </select>
                </div>
                <div class="col-md-2"><input class="form-control form-control-sm" type="number" min="1" step="1" name="amount" placeholder="Số tiền (VND) *" required></div>
                <div class="col-md-4"><input class="form-control form-control-sm" name="reference" placeholder="Mã giao dịch / biên nhận *" maxlength="100" required></div>
                <div class="col-md-2"><button class="btn btn-sm btn-primary w-100" type="submit">Ghi thanh toán</button></div>
            </form>
        @endif
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th>Thời gian</th>
                        <th>Loại</th>
                        <th>Phương thức</th>
                        <th class="text-end">Số tiền</th>
                        <th>Tham chiếu</th>
                        <th>Người ghi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($payments as $p)
                        <tr>
                            <td class="small">{{ \App\Support\VnDate::show($p->created_at) }}</td>
                            <td>{{ $p->direction === 'out' ? 'Thanh toán nợ' : 'Nhận hoàn tiền' }}</td>
                            <td>{{ $p->method === 'cash' ? 'Tiền mặt' : 'Chuyển khoản' }}</td>
                            <td class="text-end fw-semibold">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $p->amount) }}</td>
                            <td>{{ $p->reference }}</td>
                            <td class="small">{{ $p->actor_name ?? 'Hệ thống' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-center text-muted py-3">Chưa có dữ liệu</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endif

{{-- Chứng từ mua hàng (C05.10) & Đánh giá chất lượng (C05.11) --}}
<div class="row g-4">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Chứng từ mua hàng đính kèm</h2></div>
            <div class="card-body">
                @if($access['manage'])
                    <form method="post" action="{{ route('c05.documents.store', $supplier->id) }}" enctype="multipart/form-data" class="row g-2 mb-3">
                        @csrf
                        <div class="col-md-4">
                            <select class="form-select form-select-sm" name="kind" required>
                                @foreach($documentKinds as $k => $label)
                                    <option value="{{ $k }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-8"><input class="form-control form-control-sm" name="title" placeholder="Tiêu đề chứng từ *" required maxlength="160"></div>
                        <div class="col-md-4"><input class="form-control form-control-sm" name="document_number" placeholder="Số hóa đơn / chứng từ" maxlength="60"></div>
                        <div class="col-md-4"><input class="form-control form-control-sm" type="date" name="issued_on"></div>
                        <div class="col-md-4"><input class="form-control form-control-sm" type="file" name="file" required></div>
                        <div class="col-12"><button class="btn btn-sm btn-outline-primary" type="submit">Tải lên chứng từ</button></div>
                    </form>
                @endif
                @forelse($documents as $doc)
                    <div class="border rounded p-2 mb-2 d-flex justify-content-between align-items-center gap-2">
                        <div class="small">
                            <div class="fw-semibold">{{ $doc['title'] }}</div>
                            <div class="text-muted">{{ $doc['kind_label'] }} @if(! empty($doc['meta']['document_number']))· Số {{ $doc['meta']['document_number'] }}@endif · {{ \App\Support\VnDate::show($doc['created_at']) }}</div>
                        </div>
                        <a href="{{ route('c05.documents.download', $doc['id']) }}" class="btn btn-sm btn-outline-secondary">Tải xuống</a>
                    </div>
                @empty
                    <p class="text-muted small mb-0">Chưa có dữ liệu</p>
                @endforelse
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0">Đánh giá chất lượng NCC</h2>
                @if($evaluation_summary['count'] > 0)
                    <span class="badge bg-primary">TB: {{ $evaluation_summary['avg_score'] }}/5 · Trễ: {{ $evaluation_summary['total_late_deliveries'] }} · Lỗi: {{ $evaluation_summary['total_defects'] }}</span>
                @endif
            </div>
            <div class="card-body">
                @if($access['manage'])
                    <form method="post" action="{{ route('c05.evaluations.store', $supplier->id) }}" class="row g-2 mb-3">
                        @csrf
                        <div class="col-md-4">
                            <label class="form-label small w-100">Điểm (1–5)
                                <select class="form-select form-select-sm" name="score" required>
                                    @for($i = 5; $i >= 1; $i--)
                                        <option value="{{ $i }}">{{ $i }} sao</option>
                                    @endfor
                                </select>
                            </label>
                        </div>
                        <div class="col-md-4"><label class="form-label small w-100">Số lần giao trễ<input class="form-control form-control-sm" type="number" min="0" name="late_deliveries" value="0"></label></div>
                        <div class="col-md-4"><label class="form-label small w-100">Số lỗi hàng<input class="form-control form-control-sm" type="number" min="0" name="defect_count" value="0"></label></div>
                        <div class="col-12"><textarea class="form-control form-control-sm" name="comment" rows="2" placeholder="Nhận xét chất lượng giao hàng, đóng gói..."></textarea></div>
                        <div class="col-12"><button class="btn btn-sm btn-outline-primary" type="submit">Lưu đánh giá</button></div>
                    </form>
                @endif
                @forelse($evaluations as $ev)
                    <div class="border rounded p-2 mb-2 small">
                        <div class="d-flex justify-content-between">
                            <strong>{{ $ev['score'] }}/5 sao</strong>
                            <span class="text-muted">{{ \App\Support\VnDate::show($ev['evaluated_at']) }} · {{ $ev['evaluator_name'] }}</span>
                        </div>
                        <div class="text-muted">Giao trễ: {{ $ev['late_deliveries'] }} · Lỗi hàng: {{ $ev['defect_count'] }}</div>
                        @if($ev['comment'])<div class="mt-1">{{ $ev['comment'] }}</div>@endif
                    </div>
                @empty
                    <p class="text-muted small mb-0">Chưa có dữ liệu</p>
                @endforelse
            </div>
        </div>
    </div>
</div>
@endsection
