@use('App\Domains\Management\Services\D11_Asset\AssetService')
@extends('layouts.metis')
@section('title', 'Quản trị kinh doanh · '.$shop['shop_name'])
@section('topbar', 'Quản trị kinh doanh')
@section('content')
@php $money = fn ($value) => number_format((int) $value, 0, ',', '.').' ₫'; @endphp
<x-page-header title="Quản trị kinh doanh" subtitle="Combo, nhân sự – lương, chi phí – quỹ, tài sản và công nợ." />

<ul class="nav nav-pills gap-2 mb-3 flex-wrap">
    <li class="nav-item"><button class="nav-link active" data-bs-toggle="pill" data-bs-target="#combo" type="button">Combo</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#hr" type="button">Nhân sự & lương</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#fund" type="button">Chi phí & quỹ</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#assets" type="button">Tài sản & công nợ</button></li>
</ul>

<div class="tab-content">
    <div class="tab-pane fade show active" id="combo">
        <div class="row g-3">
            <div class="col-lg-5">
                <div class="card"><div class="card-header"><h2 class="h6 mb-0">Tạo combo</h2></div><div class="card-body">
                    <form method="post" action="{{ route('admin.business.combos') }}">@csrf
                        <div class="mb-2"><label class="form-label" for="combo-name">Tên combo</label><input class="form-control" id="combo-name" name="name" maxlength="120" required></div>
                        <div class="mb-2"><label class="form-label" for="combo-price">Giá combo</label><input class="form-control" id="combo-price" name="price" type="number" min="0" required></div>
                        <div class="mb-3"><label class="form-label" for="combo-description">Mô tả</label><textarea class="form-control" id="combo-description" name="description" rows="2"></textarea></div>
                        <div class="table-responsive mb-3"><table class="table table-sm align-middle mb-0"><thead><tr><th>Món</th><th class="text-end" style="width:90px">Số lượng</th></tr></thead><tbody>
                        @foreach($products as $product)
                            <tr><td><label class="d-flex gap-2 mb-0"><input type="checkbox" name="product_ids[]" value="{{ $product->id }}"><span>{{ $product->name }}</span></label></td><td><input class="form-control form-control-sm text-end" name="quantities[{{ $product->id }}]" type="number" min="1" max="99" value="1"></td></tr>
                        @endforeach
                        </tbody></table></div>
                        <button class="btn btn-primary w-100">Lưu combo</button>
                    </form>
                </div></div>
            </div>
            <div class="col-lg-7"><div class="card"><div class="card-header"><h2 class="h6 mb-0">Danh sách combo</h2></div><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th class="ps-3">Tên</th><th>Giá</th><th>Thành phần</th><th>Trạng thái</th><th></th></tr></thead><tbody>
                @foreach($combos as $combo)
                    <tr><td class="ps-3"><strong>{{ $combo->name }}</strong><div class="small text-muted">{{ $combo->description }}</div></td><td>{{ $money($combo->price) }}</td><td>{{ $combo->item_count }} dòng món</td><td><span class="badge {{ $combo->active ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' }}">{{ $combo->active ? 'Đang bán' : 'Tạm dừng' }}</span></td><td><form method="post" action="{{ route('admin.business.combos.toggle', $combo->id) }}">@csrf<button class="btn btn-sm btn-outline-secondary">{{ $combo->active ? 'Tạm dừng' : 'Mở bán' }}</button></form></td></tr>
                @endforeach
            </tbody></table></div></div></div>
        </div>
    </div>

    <div class="tab-pane fade" id="hr">
        <div class="row g-3">
            <div class="col-lg-4">
                <div class="card mb-3"><div class="card-header"><h2 class="h6 mb-0">Chấm công</h2></div><div class="card-body"><form method="post" action="{{ route('admin.business.attendance') }}">@csrf
                    <div class="mb-2"><label class="form-label">Nhân viên</label><select class="form-select" name="user_id" required>@foreach($users as $user)<option value="{{ $user->id }}">{{ $user->name }} · {{ \App\Support\StaffRoles::label($user->role) }}</option>@endforeach</select></div>
                    <div class="mb-2"><label class="form-label">Ngày</label><input class="form-control" type="date" name="work_date" value="{{ now()->toDateString() }}" required></div>
                    <div class="mb-2"><label class="form-label">Thao tác</label><select class="form-select" name="action"><option value="in">Check-in</option><option value="out">Check-out</option><option value="absent">Nghỉ</option></select></div>
                    <div class="mb-3"><input class="form-control" name="note" maxlength="255" placeholder="Ghi chú"></div><button class="btn btn-primary w-100">Cập nhật</button>
                </form></div></div>
                <div class="card"><div class="card-header"><h2 class="h6 mb-0">Ghi lương đã chi</h2></div><div class="card-body"><form method="post" action="{{ route('admin.business.salary') }}">@csrf
                    <div class="mb-2"><select class="form-select" name="user_id" required>@foreach($users as $user)<option value="{{ $user->id }}">{{ $user->name }}</option>@endforeach</select></div>
                    <div class="mb-2"><input class="form-control" name="period" placeholder="Kỳ lương YYYY-MM" pattern="[0-9]{4}-[0-9]{2}" required></div>
                    <div class="mb-2"><input class="form-control" name="amount" type="number" min="0" placeholder="Số tiền" required></div>
                    <div class="mb-2"><select class="form-select" name="method"><option value="cash">Tiền mặt</option><option value="transfer">Chuyển khoản</option></select></div>
                    <div class="mb-2"><input class="form-control" name="paid_at" type="datetime-local" value="{{ now()->format('Y-m-d\TH:i') }}" required></div>
                    <div class="mb-3"><input class="form-control" name="note" maxlength="255" placeholder="Ghi chú"></div><button class="btn btn-outline-primary w-100">Ghi lương</button>
                </form></div></div>
            </div>
            <div class="col-lg-8">
                <div class="card mb-3"><div class="card-header"><h2 class="h6 mb-0">Chấm công hôm nay</h2></div><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th class="ps-3">Nhân viên</th><th>Trạng thái</th><th>Giờ vào</th><th>Giờ ra</th><th>Phút làm</th></tr></thead><tbody>
                    @foreach($attendance as $row)<tr><td class="ps-3">{{ $row->user_name }}</td><td>{{ $row->status === 'absent' ? 'Nghỉ' : 'Có mặt' }}</td><td>{{ $row->check_in_at ? \Carbon\Carbon::parse($row->check_in_at)->format('H:i') : '—' }}</td><td>{{ $row->check_out_at ? \Carbon\Carbon::parse($row->check_out_at)->format('H:i') : '—' }}</td><td>{{ $row->minutes }}</td></tr>@endforeach
                </tbody></table></div></div>
                <div class="card"><div class="card-header"><h2 class="h6 mb-0">Lương đã ghi gần đây</h2></div><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th class="ps-3">Nhân viên</th><th>Kỳ</th><th>Số tiền</th><th>Phương thức</th></tr></thead><tbody>@foreach($salary as $row)<tr><td class="ps-3">{{ $row->user_name }}</td><td>{{ $row->period }}</td><td>{{ $money($row->amount) }}</td><td>{{ $row->method === 'cash' ? 'Tiền mặt' : 'Chuyển khoản' }}</td></tr>@endforeach</tbody></table></div></div>
            </div>
        </div>
    </div>

    <div class="tab-pane fade" id="fund">
        <div class="row g-3">
            <div class="col-lg-5">
                <div class="card mb-3"><div class="card-header"><h2 class="h6 mb-0">Ghi chi phí</h2></div><div class="card-body"><form method="post" action="{{ route('admin.business.expenses') }}">@csrf
                    <div class="row g-2"><div class="col-md-6"><input class="form-control" type="datetime-local" name="occurred_at" value="{{ now()->format('Y-m-d\TH:i') }}" required></div><div class="col-md-6"><input class="form-control" name="category" placeholder="Nhóm chi" required></div><div class="col-md-6"><input class="form-control" name="amount" type="number" min="1" placeholder="Số tiền" required></div><div class="col-md-6"><select class="form-select" name="payment_method"><option value="cash">Tiền mặt</option><option value="transfer">Chuyển khoản</option></select></div><div class="col-12"><input class="form-control" name="description" maxlength="255" placeholder="Nội dung" required></div><div class="col-12"><button class="btn btn-primary w-100">Ghi chi phí</button></div></div>
                </form></div></div>
                <div class="card"><div class="card-header"><h2 class="h6 mb-0">Nộp/rút/chuyển quỹ</h2></div><div class="card-body"><form method="post" action="{{ route('admin.business.transfers') }}">@csrf
                    <div class="row g-2"><div class="col-md-6"><input class="form-control" type="datetime-local" name="occurred_at" value="{{ now()->format('Y-m-d\TH:i') }}" required></div><div class="col-md-6"><select class="form-select" name="kind"><option value="deposit">Nộp quỹ</option><option value="withdraw">Rút quỹ</option><option value="transfer">Chuyển quỹ</option></select></div><div class="col-12"><input class="form-control" name="amount" type="number" min="1" placeholder="Số tiền" required></div><div class="col-md-6"><input class="form-control" name="from_account" placeholder="Từ tài khoản/két" required></div><div class="col-md-6"><input class="form-control" name="to_account" placeholder="Đến tài khoản/két" required></div><div class="col-12"><input class="form-control" name="note" maxlength="255" placeholder="Ghi chú"></div><div class="col-12"><button class="btn btn-outline-primary w-100">Ghi quỹ</button></div></div>
                </form></div></div>
            </div>
            <div class="col-lg-7">
                <div class="card mb-3"><div class="card-header"><h2 class="h6 mb-0">Chi phí gần đây</h2></div><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th class="ps-3">Thời gian</th><th>Nhóm</th><th>Nội dung</th><th class="text-end pe-3">Số tiền</th></tr></thead><tbody>@foreach($expenses as $row)<tr><td class="ps-3">{{ \Carbon\Carbon::parse($row->occurred_at)->format('d/m H:i') }}</td><td>{{ $row->category }}</td><td>{{ $row->description }}</td><td class="text-end pe-3">{{ $money($row->amount) }}</td></tr>@endforeach</tbody></table></div></div>
                <div class="card"><div class="card-header"><h2 class="h6 mb-0">Chuyển quỹ gần đây</h2></div><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th class="ps-3">Thời gian</th><th>Loại</th><th>Luồng</th><th class="text-end pe-3">Số tiền</th></tr></thead><tbody>@foreach($transfers as $row)<tr><td class="ps-3">{{ \Carbon\Carbon::parse($row->occurred_at)->format('d/m H:i') }}</td><td>{{ $row->kind }}</td><td>{{ $row->from_account }} → {{ $row->to_account }}</td><td class="text-end pe-3">{{ $money($row->amount) }}</td></tr>@endforeach</tbody></table></div></div>
            </div>
        </div>
        <div class="card mt-3"><div class="card-header"><h2 class="h6 mb-0">Sổ quỹ 30 ngày gần nhất</h2></div><div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th class="ps-3">Ngày</th><th class="text-end">Tiền vào</th><th class="text-end">Tiền ra</th><th class="text-end pe-3">Ròng</th></tr></thead><tbody>@foreach($cashFlow as $day)<tr><td class="ps-3">{{ \Carbon\Carbon::parse($day['date'])->format('d/m/Y') }}</td><td class="text-end">{{ $money($day['in']) }}</td><td class="text-end">{{ $money($day['out']) }}</td><td class="text-end pe-3">{{ $money($day['net']) }}</td></tr>@endforeach</tbody></table></div></div>
    </div>

    <div class="tab-pane fade" id="assets">
        <div class="row g-3">
            <div class="col-lg-5">
                <div class="card mb-3"><div class="card-header"><h2 class="h6 mb-0">Thêm tài sản</h2></div><div class="card-body"><form method="post" action="{{ route('admin.business.assets') }}">@csrf
                    <div class="row g-2"><div class="col-12"><input class="form-control" name="name" placeholder="Tên tài sản" required></div><div class="col-md-6"><input class="form-control" name="category" placeholder="Nhóm tài sản" required></div><div class="col-md-6"><input class="form-control" type="date" name="acquired_on" value="{{ now()->toDateString() }}" required></div><div class="col-md-4"><input class="form-control" type="number" name="quantity" min="1" value="1" required></div><div class="col-md-4"><input class="form-control" type="number" name="cost" min="0" placeholder="Nguyên giá" required></div><div class="col-md-4"><input class="form-control" type="number" name="residual_value" min="0" value="0" required></div><div class="col-md-6"><select class="form-select" name="status"><option value="in_use">Đang dùng</option><option value="stored">Lưu kho</option><option value="disposed">Thanh lý</option></select></div><div class="col-md-6"><input class="form-control" name="note" maxlength="255" placeholder="Ghi chú"></div><div class="col-12"><button class="btn btn-primary w-100">Lưu tài sản</button></div></div>
                </form></div></div>
                <div class="card"><div class="card-header"><h2 class="h6 mb-0">Ghi công nợ</h2></div><div class="card-body"><form method="post" action="{{ route('admin.business.debt') }}">@csrf
                    <div class="row g-2"><div class="col-12"><input class="form-control" name="party_name" placeholder="Tên khách hàng / nhà cung cấp" required></div><div class="col-md-6"><select class="form-select" name="kind"><option value="receivable">Phải thu</option><option value="payable">Phải trả</option></select></div><div class="col-md-6"><select class="form-select" name="status"><option value="open">Chưa tất toán</option><option value="closed">Đã tất toán</option></select></div><div class="col-md-6"><input class="form-control" type="number" name="amount" min="1" placeholder="Tổng nợ" required></div><div class="col-md-6"><input class="form-control" type="number" name="paid_amount" min="0" value="0" placeholder="Đã thanh toán"></div><div class="col-12"><input class="form-control" type="date" name="due_on"></div><div class="col-12"><input class="form-control" name="note" maxlength="255" placeholder="Ghi chú"></div><div class="col-12"><button class="btn btn-outline-primary w-100">Lưu công nợ</button></div></div>
                </form></div></div>
            </div>
            <div class="col-lg-7">
                <div class="card mb-3"><div class="card-header"><h2 class="h6 mb-0">Tài sản</h2></div><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th class="ps-3">Tên</th><th>Nhóm</th><th>SL</th><th>Nguyên giá</th><th>Trạng thái</th></tr></thead><tbody>@foreach($assets as $row)<tr><td class="ps-3">{{ $row->name }}</td><td>{{ AssetService::CATEGORIES[$row->category]['label'] ?? $row->category }}</td><td>{{ $row->quantity }}</td><td>{{ $money($row->cost) }}</td><td>{{ AssetService::STATUSES[$row->status] ?? $row->status }}</td></tr>@endforeach</tbody></table></div></div>
                <div class="card"><div class="card-header"><h2 class="h6 mb-0">Công nợ</h2></div><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th class="ps-3">Đối tác</th><th>Loại</th><th>Tổng nợ</th><th>Đã thanh toán</th><th>Đến hạn</th></tr></thead><tbody>@foreach($debts as $row)<tr><td class="ps-3">{{ $row->party_name }}</td><td>{{ $row->kind === 'receivable' ? 'Phải thu' : 'Phải trả' }}</td><td>{{ $money($row->amount) }}</td><td>{{ $money($row->paid_amount) }}</td><td>{{ $row->due_on ? \Carbon\Carbon::parse($row->due_on)->format('d/m/Y') : '—' }}</td></tr>@endforeach</tbody></table></div></div>
            </div>
        </div>
    </div>
</div>
@endsection
