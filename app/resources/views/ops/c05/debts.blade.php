@extends('layouts.metis')
@section('title', 'Công nợ nhà cung cấp · '.$shop['shop_name'])
@section('topbar', 'Công nợ & thời hạn thanh toán')
@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h4 mb-1">Công nợ nhà cung cấp &amp; theo dõi thời hạn thanh toán</h1>
        <p class="text-muted small mb-0">Công nợ tính từ phiếu nhập/trả đã ghi sổ trừ thanh toán thực tế. Chỉ chủ quán và kế toán được truy cập.</p>
    </div>
</div>

@include('ops.c05._nav')

<div class="row g-3 mb-4">
    <div class="col-sm-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">Tổng phải trả NCC</div>
            <div class="fs-4 fw-bold text-danger">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $schedule['total_payable']) }}</div>
        </div></div>
    </div>
    <div class="col-sm-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">NCC cần hoàn lại</div>
            <div class="fs-4 fw-bold text-success">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $schedule['total_receivable']) }}</div>
        </div></div>
    </div>
    <div class="col-sm-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">Nợ quá hạn ({{ $schedule['overdue_count'] }} phiếu)</div>
            <div class="fs-4 fw-bold text-danger">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $schedule['overdue_amount']) }}</div>
        </div></div>
    </div>
    <div class="col-sm-6 col-lg-3">
        <div class="card h-100"><div class="card-body">
            <div class="text-muted small">Sắp đến hạn ({{ $schedule['due_soon_count'] }} phiếu)</div>
            <div class="fs-4 fw-bold text-warning">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $schedule['due_soon_amount']) }}</div>
        </div></div>
    </div>
</div>

@if($access['payment'])
<details class="card mb-4">
    <summary class="card-header fw-semibold">Ghi nhận thanh toán / nhận hoàn tiền NCC</summary>
    <form method="post" action="{{ route('c05.payments.store') }}" class="card-body row g-3">
        @csrf
        <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
        <div class="col-md-4">
            <label class="form-label w-100">Nhà cung cấp
                <select class="form-select" name="supplier_id" required>
                    @foreach($suppliers as $s)
                        <option value="{{ $s->id }}">{{ $s->code }} · {{ $s->name }}</option>
                    @endforeach
                </select>
            </label>
        </div>
        <div class="col-md-3">
            <label class="form-label w-100">Loại giao dịch
                <select class="form-select" name="direction">
                    <option value="out">Thanh toán công nợ</option>
                    <option value="in">Nhận hoàn tiền từ NCC</option>
                </select>
            </label>
        </div>
        <div class="col-md-2">
            <label class="form-label w-100">Phương thức
                <select class="form-select" name="method">
                    <option value="transfer">Chuyển khoản</option>
                    <option value="cash">Tiền mặt (ca)</option>
                </select>
            </label>
        </div>
        <div class="col-md-3">
            <label class="form-label w-100">Số tiền (VND)
                <input class="form-control" type="number" min="1" step="1" name="amount" required>
            </label>
        </div>
        <div class="col-md-6">
            <label class="form-label w-100">Mã giao dịch / số chứng từ đối chiếu
                <input class="form-control" name="reference" maxlength="100" required>
            </label>
        </div>
        <div class="col-md-6">
            <label class="form-label w-100">Ghi chú
                <input class="form-control" name="note" maxlength="255">
            </label>
        </div>
        <div class="col-12">
            <button class="btn btn-primary" type="submit">Ghi nhận thanh toán</button>
        </div>
    </form>
</details>
@endif

<div class="card mb-4">
    <div class="card-header"><h2 class="h6 mb-0">Chi tiết kỳ hạn theo phiếu nhập (tính đến {{ \App\Support\VnDate::show($schedule['today']) }})</h2></div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th>Phiếu nhập</th>
                    <th>Nhà cung cấp</th>
                    <th>Ngày ghi sổ</th>
                    <th>Hạn thanh toán</th>
                    <th class="text-end">Giá trị phiếu</th>
                    <th class="text-end">Còn nợ</th>
                    <th>Trạng thái</th>
                </tr>
            </thead>
            <tbody>
                @forelse($schedule['schedules'] as $item)
                    <tr>
                        <td>#{{ $item['stock_document_id'] }}</td>
                        <td><a href="{{ route('c05.show', $item['supplier_id']) }}" class="text-decoration-none">{{ $item['supplier_code'] }} · {{ $item['supplier_name'] }}</a></td>
                        <td>{{ \App\Support\VnDate::show($item['posted_at']) }}</td>
                        <td>{{ \App\Support\VnDate::show($item['due_on']) }}</td>
                        <td class="text-end">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $item['total_cost']) }}</td>
                        <td class="text-end fw-semibold">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $item['remaining']) }}</td>
                        <td>
                            @if($item['status'] === 'overdue')
                                <span class="badge bg-danger">Quá hạn {{ abs($item['days_diff']) }} ngày</span>
                            @elseif($item['status'] === 'due_soon')
                                <span class="badge bg-warning text-dark">Còn {{ $item['days_diff'] }} ngày</span>
                            @elseif($item['status'] === 'upcoming')
                                <span class="badge bg-info-subtle text-info-emphasis">Chưa đến hạn</span>
                            @else
                                <span class="badge bg-success-subtle text-success-emphasis">Đã thanh toán</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-center text-muted py-4">Chưa có dữ liệu</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <div class="card-header"><h2 class="h6 mb-0">Lịch sử thanh toán gần đây</h2></div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th>Thời gian</th>
                    <th>Nhà cung cấp</th>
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
                        <td>{{ \App\Support\VnDate::show($p->created_at) }}</td>
                        <td>{{ $p->supplier_code }} · {{ $p->supplier_name }}</td>
                        <td>{{ $p->direction === 'out' ? 'Thanh toán nợ' : 'Nhận hoàn tiền' }}</td>
                        <td>{{ $p->method === 'cash' ? 'Tiền mặt' : 'Chuyển khoản' }}</td>
                        <td class="text-end fw-semibold">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $p->amount) }}</td>
                        <td>{{ $p->reference }}</td>
                        <td>{{ $p->actor_name ?? 'Hệ thống' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-center text-muted py-4">Chưa có dữ liệu</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
