@extends('layouts.metis')
@section('title', 'Nhập sản phẩm từ Excel/CSV (D02.30) · '.$shop['shop_name'])
@section('topbar', 'Nhập danh sách sản phẩm')
@section('content')
<x-page-header title="Nhập sản phẩm từ Excel / CSV" subtitle="Tải tệp mẫu, kiểm tra lỗi từng dòng trước khi ghi nhận. Nếu có bất kỳ lỗi nào, toàn bộ giao dịch sẽ rollback." :back="['url' => route('d02.index'), 'label' => 'Danh sách sản phẩm']">
    <a class="btn btn-outline-secondary" href="{{ route('d02.import.template') }}"><i class="bi bi-file-earmark-spreadsheet me-1"></i> Tải tệp mẫu CSV</a>
</x-page-header>

<div class="card mb-4">
    <div class="card-body">
        <form method="post" action="{{ route('d02.import.preview') }}" enctype="multipart/form-data" class="row g-3 align-items-end">
            @csrf
            <div class="col-md-8">
                <label class="form-label" for="import-file">Chọn tệp CSV hoặc XLSX (tối đa 5MB)</label>
                <input class="form-control" id="import-file" type="file" name="file" accept=".csv,.txt,.xlsx" required>
            </div>
            <div class="col-md-4 d-grid">
                <button class="btn btn-primary" type="submit"><i class="bi bi-eye me-1"></i> Kiểm tra & Xem trước</button>
            </div>
        </form>
    </div>
</div>

@if($preview)
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h2 class="h6 mb-0">Kết quả kiểm tra: {{ $preview['valid_count'] }} hợp lệ / {{ $preview['error_count'] }} lỗi</h2>
            @if($preview['can_commit'])
                <form method="post" action="{{ route('d02.import.commit') }}">
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                    <input type="hidden" name="rows_json" value="{{ $rawRowsJson }}">
                    <button class="btn btn-success btn-sm" type="submit"><i class="bi bi-check2-all me-1"></i> Xác nhận Import ({{ $preview['valid_count'] }} dòng)</button>
                </form>
            @else
                <span class="badge bg-danger-subtle text-danger-emphasis">Có lỗi validate — không thể ghi dữ liệu nửa chừng</span>
            @endif
        </div>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th class="ps-3">Dòng</th><th>Thao tác</th><th>SKU</th><th>Tên món</th><th>Danh mục</th><th class="text-end">Giá VND</th><th class="pe-3">Trạng thái kiểm tra</th></tr></thead>
                <tbody>
                @foreach($preview['rows'] as $row)
                    <tr class="{{ $row['valid'] ? '' : 'table-danger' }}">
                        <td class="ps-3">{{ $row['row_number'] }}</td>
                        <td>{{ $row['action'] === 'update' ? 'Cập nhật' : 'Tạo mới' }}</td>
                        <td class="font-monospace small">{{ $row['sku'] }}</td>
                        <td>{{ $row['name'] }}</td>
                        <td>{{ $row['category_name'] }}</td>
                        <td class="text-end">{{ number_format($row['price'], 0, ',', '.') }} ₫</td>
                        <td class="pe-3">
                            @if($row['valid'])
                                <span class="badge bg-success-subtle text-success-emphasis">Hợp lệ</span>
                            @else
                                <span class="text-danger small">{{ implode('; ', $row['errors']) }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endif
@endsection
