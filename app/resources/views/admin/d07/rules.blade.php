@extends('layouts.metis')
@section('title', 'Quy tắc lương & Phụ cấp · '.$shop['shop_name'])
@section('topbar', 'Quy tắc lương, Phụ cấp, Thưởng & Tip')
@section('content')
<x-page-header
    title="Thiết lập quy tắc lương & Khoản cộng/trừ"
    subtitle="Quản lý mức lương theo giờ/ca/tháng kèm ngày hiệu lực, hệ số tăng ca, phụ cấp, thưởng, khấu trừ hợp lệ, tạm ứng và chia tiền tip."
    :back="['url' => route('d07.index'), 'label' => 'Về danh sách bảng lương']"
>
    <a class="btn btn-primary" href="{{ route('d07.runs.create', ['period' => $period, 'branch_id' => $branchId]) }}">
        <i class="bi bi-calculator me-1"></i>Lập bảng lương kỳ {{ $period }}
    </a>
</x-page-header>

{{-- Bộ lọc kỳ & cơ sở --}}
<div class="card mb-4">
    <div class="card-body">
        <form method="get" action="{{ route('d07.rules') }}" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small" for="rule-period">Kỳ áp dụng (YYYY-MM)</label>
                <input class="form-control form-control-sm" id="rule-period" name="period" value="{{ $period }}" placeholder="2026-12">
            </div>
            @if($isOwner)
            <div class="col-md-3">
                <label class="form-label small" for="rule-branch">Cơ sở</label>
                <select class="form-select form-select-sm" id="rule-branch" name="branch_id">
                    @foreach($branches as $br)
                        <option value="{{ $br->id }}" @selected((int) $branchId === (int) $br->id)>{{ $br->name }}</option>
                    @endforeach
                </select>
            </div>
            @endif
            <div class="col-md-2 d-grid">
                <button class="btn btn-sm btn-outline-primary" type="submit">Xem quy tắc kỳ</button>
            </div>
        </form>
    </div>
</div>

{{-- Chính sách chung & Thiết lập mức lương nhân viên (D07.01..D07.04) --}}
<div class="row g-3 mb-4">
    <div class="col-lg-5">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Chính sách tăng ca & Chuẩn kỳ công</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('d07.rules.overtime.store') }}" class="row g-2">
                    @csrf
                    <input type="hidden" name="branch_id" value="{{ $branchId }}">
                    <div class="col-md-6">
                        <label class="form-label small" for="pol-ot">Hệ số tăng ca (%)</label>
                        <input class="form-control form-control-sm" id="pol-ot" type="number" name="overtime_multiplier_pct" min="100" max="500" value="{{ $policy['overtime_multiplier_pct'] }}" required>
                        <small class="text-muted">VD: 150 = 1.5x, 200 = 2.0x</small>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small" for="pol-cap">Trần khấu trừ tối đa (%)</label>
                        <input class="form-control form-control-sm" id="pol-cap" type="number" name="deduction_cap_pct" min="1" max="100" value="{{ $policy['deduction_cap_pct'] }}" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="pol-days">Ngày chuẩn</label>
                        <input class="form-control form-control-sm" id="pol-days" type="number" name="standard_days" min="1" max="31" value="{{ $policy['standard_days'] }}" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="pol-hours">Giờ chuẩn</label>
                        <input class="form-control form-control-sm" id="pol-hours" type="number" name="standard_hours" min="1" max="400" value="{{ $policy['standard_hours'] }}" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="pol-eff">Hiệu lực từ</label>
                        <input class="form-control form-control-sm" id="pol-eff" type="date" name="effective_date" value="{{ now()->toDateString() }}" required>
                    </div>
                    <div class="col-12 d-grid mt-2">
                        <button class="btn btn-sm btn-outline-primary" type="submit">Lưu chính sách kỳ</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Thiết lập mức lương nhân viên</h2></div>
            <div class="card-body">
                <p class="small text-muted mb-2">Mức đặt ở đây được ưu tiên hơn mức trong hồ sơ. Đã đặt ở đây thì lần sau đổi lương cũng đổi ở đây.</p>
                <form method="post" action="{{ route('d07.rules.rates.store') }}" class="row g-2">
                    @csrf
                    <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <div class="col-md-4">
                        <label class="form-label small" for="rate-user">Nhân viên</label>
                        <select class="form-select form-select-sm" id="rate-user" name="user_id" required>
                            <option value="">-- Chọn nhân viên --</option>
                            @foreach($staffList as $st)
                                <option value="{{ $st->id }}">{{ $st->display_name }} ({{ $st->employee_code ?? 'U-'.$st->id }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="rate-basis">Hình thức lương</label>
                        <select class="form-select form-select-sm" id="rate-basis" name="pay_basis" required>
                            @foreach($payBases as $bKey => $bLabel)
                                <option value="{{ $bKey }}">{{ $bLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="rate-eff">Ngày hiệu lực</label>
                        <input class="form-control form-control-sm" id="rate-eff" type="date" name="effective_date" value="{{ now()->toDateString() }}" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small" for="rate-hourly">Lương giờ (VND)</label>
                        <input class="form-control form-control-sm" id="rate-hourly" type="number" name="hourly_rate" min="0" value="0">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small" for="rate-shift">Lương ca mặc định</label>
                        <input class="form-control form-control-sm" id="rate-shift" type="number" name="shift_rate" min="0" value="0">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small" for="rate-monthly">Lương tháng (VND)</label>
                        <input class="form-control form-control-sm" id="rate-monthly" type="number" name="monthly_salary" min="0" value="0">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small" for="rate-ot">Hệ số OT (%)</label>
                        <input class="form-control form-control-sm" id="rate-ot" type="number" name="overtime_multiplier_pct" min="100" max="500" value="{{ $policy['overtime_multiplier_pct'] }}">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="rate-proration">Phân bổ lương tháng</label>
                        <select class="form-select form-select-sm" id="rate-proration" name="monthly_proration">
                            @foreach($monthlyProrations as $pKey => $pLabel)
                                <option value="{{ $pKey }}">{{ $pLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small" for="rate-days">Ngày chuẩn</label>
                        <input class="form-control form-control-sm" id="rate-days" type="number" name="standard_days" min="1" max="31" value="{{ $policy['standard_days'] }}">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="rate-shift-map">Mức theo mã ca (Mã:Tiền)</label>
                        <input class="form-control form-control-sm" id="rate-shift-map" name="shift_rates_text" placeholder="VD: CA-SANG:120000, CA-DEM:160000">
                    </div>
                    <div class="col-md-2 d-grid align-items-end">
                        <button class="btn btn-sm btn-primary mt-md-4" type="submit">Lưu mức</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

{{-- Bảng mức lương hiện hành của nhân viên --}}
<div class="card mb-4">
    <div class="card-header"><h2 class="h6 mb-0">Mức lương đang hiệu lực theo nhân sự</h2></div>
    @if($staffList->isEmpty())
        <div class="card-body text-center text-muted py-4">Chưa có dữ liệu nhân viên trong cơ sở này.</div>
    @else
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Nhân viên</th>
                        <th>Hình thức</th>
                        <th class="text-end">Lương giờ</th>
                        <th class="text-end">Lương ca</th>
                        <th class="text-end">Lương tháng</th>
                        <th class="text-end">Hệ số OT</th>
                        <th class="text-end">Tạm ứng chưa trừ</th>
                        <th class="pe-3">Hiệu lực từ</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($staffList as $st)
                        @php $er = $st->effective_rate; @endphp
                        <tr>
                            <td class="ps-3">
                                <div class="fw-semibold">{{ $st->display_name }}</div>
                                <small class="text-muted font-monospace">{{ $st->employee_code ?? 'U-'.$st->id }}</small>
                            </td>
                            <td>{{ $payBases[$er['pay_basis']] ?? $er['pay_basis'] }}</td>
                            <td class="text-end">{{ \App\Domains\Shared\MoneyService::formatVnd($er['hourly_rate']) }}</td>
                            <td class="text-end">{{ \App\Domains\Shared\MoneyService::formatVnd($er['shift_rate']) }}</td>
                            <td class="text-end">{{ \App\Domains\Shared\MoneyService::formatVnd($er['monthly_salary']) }}</td>
                            <td class="text-end">{{ $er['overtime_multiplier_pct'] }}%</td>
                            <td class="text-end">{{ \App\Domains\Shared\MoneyService::formatVnd($st->advance_balance['remaining_advance']) }}</td>
                            <td class="pe-3">{{ $er['entry_id'] === null ? 'Theo hồ sơ' : \App\Support\VnDate::show($er['effective_date']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

{{-- Phụ cấp, Thưởng, Khấu trừ, Tạm ứng, Tip (D07.05..D07.09) --}}
<div class="row g-3 mb-4">
    <div class="col-lg-4">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Thêm phụ cấp</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('d07.rules.allowances.store') }}" class="row g-2">
                    @csrf
                    <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <input type="hidden" name="period" value="{{ $period }}">
                    <input type="hidden" name="branch_id" value="{{ $branchId }}">
                    <div class="col-12">
                        <label class="form-label small">Nhân viên áp dụng</label>
                        <select class="form-select form-select-sm" name="user_id">
                            <option value="">Tất cả nhân viên cơ sở</option>
                            @foreach($staffList as $st)
                                <option value="{{ $st->id }}">{{ $st->display_name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small">Loại phụ cấp</label>
                        <select class="form-select form-select-sm" name="allowance_type" required>
                            @foreach($allowanceTypes as $aKey => $aLabel)
                                <option value="{{ $aKey }}">{{ $aLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small">Tên khoản phụ cấp</label>
                        <input class="form-control form-control-sm" name="title" value="Phụ cấp ăn ca" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small">Số tiền (VND)</label>
                        <input class="form-control form-control-sm" type="number" name="amount" min="1" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small">Số ca tối thiểu</label>
                        <input class="form-control form-control-sm" type="number" name="min_shifts" min="0" value="0">
                    </div>
                    <div class="col-12 d-grid mt-2">
                        <button class="btn btn-sm btn-outline-primary" type="submit">Lưu phụ cấp</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Thêm tiền thưởng</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('d07.rules.bonuses.store') }}" class="row g-2">
                    @csrf
                    <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <input type="hidden" name="period" value="{{ $period }}">
                    <input type="hidden" name="branch_id" value="{{ $branchId }}">
                    <div class="col-12">
                        <label class="form-label small">Nhân viên</label>
                        <select class="form-select form-select-sm" name="user_id" required>
                            <option value="">-- Chọn nhân viên --</option>
                            @foreach($staffList as $st)
                                <option value="{{ $st->id }}">{{ $st->display_name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-12">
                        <label class="form-label small">Số tiền thưởng (VND)</label>
                        <input class="form-control form-control-sm" type="number" name="amount" min="1" required>
                    </div>
                    <div class="col-12">
                        <label class="form-label small">Lý do thưởng</label>
                        <input class="form-control form-control-sm" name="reason" required placeholder="VD: Đạt KPI doanh thu / chuyên cần">
                    </div>
                    <div class="col-12 d-grid mt-2">
                        <button class="btn btn-sm btn-outline-success" type="submit">Lưu khoản thưởng</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Khấu trừ hợp lệ</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('d07.rules.deductions.store') }}" class="row g-2">
                    @csrf
                    <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <input type="hidden" name="period" value="{{ $period }}">
                    <input type="hidden" name="branch_id" value="{{ $branchId }}">
                    <div class="col-12">
                        <label class="form-label small">Nhân viên</label>
                        <select class="form-select form-select-sm" name="user_id" required>
                            <option value="">-- Chọn nhân viên --</option>
                            @foreach($staffList as $st)
                                <option value="{{ $st->id }}">{{ $st->display_name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-7">
                        <label class="form-label small">Số tiền khấu trừ (VND)</label>
                        <input class="form-control form-control-sm" type="number" name="amount" min="1" required>
                    </div>
                    <div class="col-md-5">
                        <label class="form-label small">Trần tối đa (%)</label>
                        <input class="form-control form-control-sm" type="number" name="max_percent_cap" min="1" max="100" value="{{ $policy['deduction_cap_pct'] }}">
                    </div>
                    <div class="col-12">
                        <label class="form-label small">Căn cứ khấu trừ</label>
                        <input class="form-control form-control-sm" name="basis" required placeholder="VD: Biên bản làm vỡ dụng cụ">
                    </div>
                    <div class="col-12 d-grid mt-2">
                        <button class="btn btn-sm btn-outline-danger" type="submit">Lưu khấu trừ</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Ghi nhận tạm ứng lương</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('d07.rules.advances.store') }}" class="row g-2 align-items-end">
                    @csrf
                    <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <input type="hidden" name="period" value="{{ $period }}">
                    <input type="hidden" name="branch_id" value="{{ $branchId }}">
                    <div class="col-md-5">
                        <label class="form-label small">Nhân viên</label>
                        <select class="form-select form-select-sm" name="user_id" required>
                            <option value="">-- Chọn nhân viên --</option>
                            @foreach($staffList as $st)
                                <option value="{{ $st->id }}">{{ $st->display_name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small">Số tiền (VND)</label>
                        <input class="form-control form-control-sm" type="number" name="amount" min="1" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small">Ghi chú</label>
                        <input class="form-control form-control-sm" name="note" placeholder="Ứng lương giữa kỳ">
                    </div>
                    <div class="col-12 d-grid mt-2">
                        <button class="btn btn-sm btn-outline-warning" type="submit">Ghi nhận tạm ứng</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Quỹ tiền tip & Phân bổ</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('d07.rules.tips.store') }}" class="row g-2 align-items-end">
                    @csrf
                    <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <input type="hidden" name="period" value="{{ $period }}">
                    <input type="hidden" name="branch_id" value="{{ $branchId }}">
                    <div class="col-md-4">
                        <label class="form-label small">Tổng tip kỳ (VND)</label>
                        <input class="form-control form-control-sm" type="number" name="total_amount" min="1" required>
                    </div>
                    <div class="col-md-5">
                        <label class="form-label small">Quy tắc chia</label>
                        <select class="form-select form-select-sm" name="distribution_rule" required>
                            @foreach($tipRules as $tKey => $tLabel)
                                <option value="{{ $tKey }}">{{ $tLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-3 d-grid">
                        <button class="btn btn-sm btn-outline-info" type="submit">Lưu quỹ tip</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

{{-- Danh sách khoản cộng/trừ phát sinh trong kỳ --}}
<div class="card">
    <div class="card-header"><h2 class="h6 mb-0">Các khoản phụ cấp / thưởng / khấu trừ / tạm ứng / tip kỳ {{ $period }}</h2></div>
    @php
        $allEntries = collect()
            ->merge($entries['allowances']->map(fn ($x) => (object) ['id' => $x->entry_id, 'kind' => 'Phụ cấp', 'who' => $x->user_display_name, 'amount' => $x->amount, 'detail' => $x->title.' (tối thiểu '.$x->min_shifts.' ca)']))
            ->merge($entries['bonuses']->map(fn ($x) => (object) ['id' => $x->entry_id, 'kind' => 'Thưởng', 'who' => $x->user_display_name, 'amount' => $x->amount, 'detail' => $x->reason.' · Duyệt: '.$x->approved_by_name]))
            ->merge($entries['deductions']->map(fn ($x) => (object) ['id' => $x->entry_id, 'kind' => 'Khấu trừ', 'who' => $x->user_display_name, 'amount' => $x->amount, 'detail' => $x->basis.' (trần '.$x->max_percent_cap.'%)']))
            ->merge($entries['advances']->map(fn ($x) => (object) ['id' => $x->entry_id, 'kind' => 'Tạm ứng', 'who' => $x->user_display_name, 'amount' => $x->amount, 'detail' => $x->note ?? 'Tạm ứng']))
            ->merge($entries['tip_pools']->map(fn ($x) => (object) ['id' => $x->entry_id, 'kind' => 'Quỹ tip', 'who' => 'Theo quy tắc', 'amount' => $x->total_amount, 'detail' => $tipRules[$x->distribution_rule] ?? $x->distribution_rule]));
    @endphp
    @if($allEntries->isEmpty())
        <div class="card-body text-center text-muted py-4">Chưa có dữ liệu khoản cộng/trừ trong kỳ {{ $period }}.</div>
    @else
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Loại</th>
                        <th>Đối tượng</th>
                        <th>Diễn giải</th>
                        <th class="text-end">Số tiền</th>
                        <th class="text-end pe-3">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($allEntries as $ent)
                        <tr>
                            <td class="ps-3"><span class="badge text-bg-light border">{{ $ent->kind }}</span></td>
                            <td>{{ $ent->who }}</td>
                            <td>{{ $ent->detail }}</td>
                            <td class="text-end fw-semibold">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $ent->amount) }}</td>
                            <td class="text-end pe-3">
                                <form method="post" action="{{ route('d07.rules.entries.cancel', $ent->id) }}">
                                    @csrf
                                    <button class="btn btn-sm btn-outline-secondary" type="submit">Hủy hiệu lực</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
