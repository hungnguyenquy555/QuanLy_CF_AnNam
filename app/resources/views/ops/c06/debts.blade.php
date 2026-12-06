@extends('layouts.metis')
@section('title', 'Công nợ & thanh toán NCC · '.$shop['shop_name'])
@section('topbar', 'Công nợ nhà cung cấp')
@section('content')
@php
    use App\Domains\Shared\MoneyService;
@endphp

<x-page-header title="Công nợ & thanh toán nhà cung cấp (C06.11, C06.12, C06.14)"
               subtitle="Chỉ chủ quán và kế toán được xem công nợ, ghi nhận thanh toán hoặc nhận hoàn tiền từ nhà cung cấp.">
    <a class="btn btn-outline-secondary" href="{{ route('c06.index') }}">Về đơn mua hàng</a>
</x-page-header>

@include('ops.c06._nav')

<div class="stat-strip">
    <div class="stat">
        <span class="stat-label">Tổng phải trả NCC</span>
        <span class="stat-value text-danger">{{ MoneyService::formatVnd($totals['payable']) }}</span>
    </div>
    <div class="stat">
        <span class="stat-label">NCC cần hoàn lại</span>
        <span class="stat-value text-success">{{ MoneyService::formatVnd($totals['refundable']) }}</span>
    </div>
    <div class="stat">
        <span class="stat-label">Tổng giá trị đã nhập</span>
        <span class="stat-value">{{ MoneyService::formatVnd($totals['receipts']) }}</span>
    </div>
    <div class="stat">
        <span class="stat-label">Tổng giá trị trả hàng</span>
        <span class="stat-value">{{ MoneyService::formatVnd($totals['returns']) }}</span>
    </div>
</div>

@if($access['payments'])
    <div class="card mb-3">
        <div class="card-header"><h2 class="h6 mb-0">Ghi nhận thanh toán công nợ hoặc nhận hoàn tiền NCC</h2></div>
        <div class="card-body">
            <form method="post" action="{{ route('c06.payments.store') }}" class="row g-3">
                @csrf
                <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                <div class="col-md-4">
                    <label class="form-label w-100">Nhà cung cấp
                        <select class="form-select" name="supplier_id" required>
                            @foreach($allSuppliers as $supplier)
                                <option value="{{ $supplier->id }}">{{ $supplier->code }} · {{ $supplier->name }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
                <div class="col-md-2">
                    <label class="form-label w-100">Loại giao dịch
                        <select class="form-select" name="direction">
                            <option value="out">Thanh toán nợ NCC</option>
                            <option value="in">Nhận hoàn tiền từ NCC</option>
                        </select>
                    </label>
                </div>
                <div class="col-md-2">
                    <label class="form-label w-100">Phương thức
                        <select class="form-select" name="method">
                            <option value="transfer">Chuyển khoản</option>
                            <option value="cash">Tiền mặt (ca mở)</option>
                        </select>
                    </label>
                </div>
                <div class="col-md-2">
                    <label class="form-label w-100">Số tiền (VND)
                        <input class="form-control" type="number" min="1" step="1" name="amount" required>
                    </label>
                </div>
                <div class="col-md-2">
                    <label class="form-label w-100">Mã tham chiếu
                        <input class="form-control" name="reference" maxlength="100" required placeholder="UNC / Biên lai">
                    </label>
                </div>
                <div class="col-12">
                    <button class="btn btn-primary" type="submit">Ghi nhận giao dịch</button>
                </div>
            </form>
        </div>
    </div>
@endif

<div class="card mb-3">
    <div class="card-header"><h2 class="h6 mb-0">Số dư công nợ theo nhà cung cấp</h2></div>
    <div class="card-body p-0">
        @if($suppliers->isEmpty())
            <div class="empty-state">
                <strong>Chưa có dữ liệu</strong>
                <span>Chưa có nhà cung cấp nào.</span>
            </div>
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Nhà cung cấp</th>
                            <th class="text-end">Đã nhập</th>
                            <th class="text-end">Đã trả hàng</th>
                            <th class="text-end">Đã thanh toán</th>
                            <th class="text-end">Đã nhận hoàn</th>
                            <th class="text-end">Số dư công nợ</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($suppliers as $supplier)
                            <tr>
                                <td class="fw-semibold">{{ $supplier->code }} · {{ $supplier->name }}</td>
                                <td class="text-end">{{ MoneyService::formatVnd((int) $supplier->receipts_total) }}</td>
                                <td class="text-end">{{ MoneyService::formatVnd((int) $supplier->returns_total) }}</td>
                                <td class="text-end">{{ MoneyService::formatVnd((int) $supplier->paid_out) }}</td>
                                <td class="text-end">{{ MoneyService::formatVnd((int) $supplier->refund_in) }}</td>
                                <td class="text-end fw-semibold {{ $supplier->balance > 0 ? 'text-danger' : ($supplier->balance < 0 ? 'text-success' : '') }}">
                                    {{ MoneyService::formatVnd((int) $supplier->balance) }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>

<div class="card">
    <div class="card-header"><h2 class="h6 mb-0">Lịch sử thanh toán & hoàn tiền NCC</h2></div>
    <div class="card-body p-0">
        @if($payments->isEmpty())
            <div class="empty-state">
                <strong>Chưa có dữ liệu</strong>
                <span>Chưa có giao dịch thanh toán hoặc hoàn tiền nhà cung cấp.</span>
            </div>
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Thời gian</th>
                            <th>Nhà cung cấp</th>
                            <th>Loại</th>
                            <th>Phương thức</th>
                            <th class="text-end">Số tiền</th>
                            <th>Tham chiếu</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($payments as $p)
                            <tr>
                                <td>{{ \Illuminate\Support\Carbon::parse($p->created_at)->format('d/m/Y H:i') }}</td>
                                <td>{{ $p->supplier_name }}</td>
                                <td>{{ $p->direction === 'out' ? 'Thanh toán công nợ' : 'Nhận hoàn tiền' }}</td>
                                <td>{{ $p->method === 'cash' ? 'Tiền mặt' : 'Chuyển khoản' }}</td>
                                <td class="text-end fw-semibold">{{ MoneyService::formatVnd((int) $p->amount) }}</td>
                                <td>{{ $p->reference }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
@endsection
