@extends('layouts.metis')
@section('title', 'Thu chi định kỳ · '.$shop['shop_name'])
@section('topbar', 'Khoản thu chi định kỳ')

@section('content')
<x-page-header
    title="Quản lý khoản thu chi định kỳ"
    subtitle="Quản lý lịch lặp và sinh phiếu nháp đến hạn — không tự động ghi sổ quỹ hay đánh dấu đã thanh toán."
    :back="['url' => route('d08.index'), 'label' => 'Về tổng quan D08']"
>
    <form method="post" action="{{ route('d08.recurring.generate-due') }}" class="d-inline">
        @csrf
        <button class="btn btn-primary" type="submit">
            <i class="bi bi-file-earmark-plus me-1"></i> Sinh phiếu nháp đến hạn
        </button>
    </form>
</x-page-header>

@if($canFullManage)
<div class="card mb-4">
    <div class="card-header"><h2 class="h6 mb-0">Thêm lịch thu chi định kỳ</h2></div>
    <div class="card-body">
        @if($categories->isEmpty())
            <div class="alert alert-warning mb-0">Vui lòng khởi tạo danh mục thu chi trước khi tạo khoản định kỳ.</div>
        @else
            <form method="post" action="{{ route('d08.recurring.store') }}" class="row g-3">
                @csrf
                <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <div class="col-md-3">
                    <label class="form-label" for="rec-title">Tên khoản định kỳ <span class="text-danger">*</span></label>
                    <input class="form-control" id="rec-title" name="title" required placeholder="VD: Tiền thuê mặt bằng tháng">
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="rec-dir">Loại</label>
                    <select class="form-select" id="rec-dir" name="direction">
                        <option value="out">Khoản chi</option>
                        <option value="in">Khoản thu</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="rec-cat">Danh mục</label>
                    <select class="form-select" id="rec-cat" name="category_code" required>
                        @foreach($categories as $cat)
                            <option value="{{ $cat->code }}">[{{ $cat->direction === 'in' ? 'Thu' : 'Chi' }}] {{ $cat->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="rec-amount">Số tiền (VND) <span class="text-danger">*</span></label>
                    <input class="form-control" id="rec-amount" type="number" name="amount" min="1" required>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="rec-fund">Quỹ</label>
                    <select class="form-select" id="rec-fund" name="fund">
                        @foreach($funds as $fKey => $fLabel)
                            <option value="{{ $fKey }}">{{ $fLabel }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="rec-freq">Chu kỳ</label>
                    <select class="form-select" id="rec-freq" name="frequency">
                        @foreach($frequencies as $k => $label)
                            <option value="{{ $k }}" @selected($k === 'monthly')>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="rec-due">Ngày đến hạn</label>
                    <input class="form-control" id="rec-due" type="date" name="next_due_date" value="{{ now()->toDateString() }}" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="rec-cp">Đối tượng / Nhà cung cấp</label>
                    <input class="form-control" id="rec-cp" name="counterparty" placeholder="Chủ nhà, VNPT...">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="rec-desc">Diễn giải mẫu</label>
                    <input class="form-control" id="rec-desc" name="description" placeholder="Nội dung phiếu nháp">
                </div>
                <div class="col-md-2 d-flex align-items-end">
                    <button class="btn btn-primary w-100" type="submit">Lưu lịch định kỳ</button>
                </div>
            </form>
        @endif
    </div>
</div>
@endif

<div class="card">
    @if($items->isEmpty())
        <div class="card-body text-center text-muted py-5">
            <strong>Chưa có dữ liệu</strong>
            <div class="small mt-1">Chưa có mẫu thu chi định kỳ nào được thiết lập.</div>
        </div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Mã / Tên</th>
                        <th>Danh mục / Quỹ</th>
                        <th>Chu kỳ</th>
                        <th>Đến hạn</th>
                        <th class="text-end">Số tiền</th>
                        <th>Trạng thái</th>
                        <th class="text-end pe-3">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($items as $item)
                    <tr class="{{ $item->active ? '' : 'table-secondary opacity-75' }}">
                        <td class="ps-3">
                            <div class="font-monospace fw-semibold">{{ $item->code }}</div>
                            <div>{{ $item->title }}</div>
                        </td>
                        <td>
                            <div>{{ $item->category_name }}</div>
                            <small class="text-muted">{{ $item->fund_label }} · {{ $item->counterparty ?: '—' }}</small>
                        </td>
                        <td>{{ $item->frequency_label }}</td>
                        <td>
                            <span>{{ \App\Support\VnDate::show($item->next_due_date) }}</span>
                            @if($item->is_due)
                                <span class="badge bg-warning-subtle text-warning-emphasis ms-1">Đến hạn</span>
                            @endif
                        </td>
                        <td class="text-end fw-semibold">{{ $item->amount_formatted }}</td>
                        <td>
                            <span class="badge {{ $item->active ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' }}">
                                {{ $item->active ? 'Đang bật' : 'Tạm ngưng' }}
                            </span>
                            <div class="small text-muted">Đã sinh: {{ $item->generated_count }} nháp</div>
                        </td>
                        <td class="text-end pe-3 text-nowrap">
                            @if($item->active)
                                <form method="post" action="{{ route('d08.recurring.generate', $item->id) }}" class="d-inline">
                                    @csrf
                                    <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                    <button class="btn btn-sm btn-outline-primary" type="submit">Sinh phiếu nháp</button>
                                </form>
                            @endif
                            @if($canFullManage)
                                <form method="post" action="{{ route('d08.recurring.toggle', $item->id) }}" class="d-inline">
                                    @csrf
                                    <button class="btn btn-sm btn-outline-secondary" type="submit">{{ $item->active ? 'Tạm ngưng' : 'Bật lại' }}</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
