@extends('layouts.metis')
@section('title', 'Cập nhật hàng loạt sản phẩm (D02.29) · '.$shop['shop_name'])
@section('topbar', 'Cập nhật hàng loạt')
@section('content')
<x-page-header title="Cập nhật hàng loạt sản phẩm" subtitle="Chọn sản phẩm, xem trước các thay đổi và xác nhận cập nhật." :back="['url' => route('d02.index'), 'label' => 'Danh sách sản phẩm']" />

<div class="card mb-4">
    <div class="card-body">
        <form method="post" action="{{ route('d02.bulk.preview') }}">
            @csrf
            <div class="row g-3 mb-3">
                <div class="col-md-4">
                    <label class="form-label" for="bulk-action">Thao tác</label>
                    <select class="form-select" id="bulk-action" name="action" required>
                        <option value="set_available">Mở bán hàng loạt</option>
                        <option value="set_sold_out">Đánh dấu tạm hết hàng loạt</option>
                        <option value="discontinue">Ngừng kinh doanh hàng loạt</option>
                        <option value="change_category">Đổi danh mục</option>
                        <option value="change_station">Đổi quầy pha chế</option>
                        <option value="adjust_price_fixed">Đặt giá cố định (VND)</option>
                        <option value="adjust_price_delta">Tăng/giảm số tiền (VND)</option>
                        <option value="adjust_price_percent">Tăng/giảm theo %</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="bulk-price">Giá trị điều chỉnh giá / %</label>
                    <input class="form-control" id="bulk-price" name="price_value" placeholder="Ví dụ: 40000 hoặc -5000 hoặc 10">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="bulk-reason">Lý do cập nhật</label>
                    <input class="form-control" id="bulk-reason" name="reason" maxlength="255" placeholder="Ví dụ: Điều chỉnh giá quý mới">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="bulk-cat">Danh mục đích (nếu đổi danh mục)</label>
                    <select class="form-select" id="bulk-cat" name="category_id">
                        <option value="">-- Chọn danh mục --</option>
                        @foreach($categories as $category)
                            <option value="{{ $category->id }}">{{ $category->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="bulk-station">Quầy pha chế đích</label>
                    <select class="form-select" id="bulk-station" name="station_code">
                        <option value="">-- Chưa gán --</option>
                        @foreach($stations as $st)
                            <option value="{{ $st->code }}">{{ $st->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="bulk-soldout">Lý do tạm hết (nếu khóa)</label>
                    <input class="form-control" id="bulk-soldout" name="sold_out_reason" maxlength="255">
                </div>
            </div>

            <div class="table-responsive mb-3" style="max-height:320px;overflow:auto">
                <table class="table table-sm align-middle">
                    <thead><tr><th>Chọn</th><th>SKU</th><th>Tên sản phẩm</th><th>Danh mục</th><th class="text-end">Giá hiện tại</th></tr></thead>
                    <tbody>
                    @foreach($products as $product)
                        <tr>
                            <td><input class="form-check-input" type="checkbox" name="product_ids[]" value="{{ $product->id }}" @checked(in_array($product->id, $preview['input']['product_ids'] ?? [], false))></td>
                            <td class="font-monospace small">{{ $product->sku }}</td>
                            <td>{{ $product->name }}</td>
                            <td>{{ $product->category }}</td>
                            <td class="text-end">{{ \App\Domains\Shared\MoneyService::formatVnd((int) $product->price) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <button class="btn btn-primary" type="submit"><i class="bi bi-eye me-1"></i> Xem trước thay đổi</button>
        </form>
    </div>
</div>

@if($preview)
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h2 class="h6 mb-0">Xem trước: {{ $preview['valid_count'] }} hợp lệ / {{ $preview['error_count'] }} lỗi</h2>
            @if($preview['valid_count'] > 0)
                <form method="post" action="{{ route('d02.bulk.commit') }}">
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                    <input type="hidden" name="action" value="{{ $preview['action'] }}">
                    @foreach($preview['input']['product_ids'] ?? [] as $pid)
                        <input type="hidden" name="product_ids[]" value="{{ $pid }}">
                    @endforeach
                    <input type="hidden" name="category_id" value="{{ $preview['input']['category_id'] ?? '' }}">
                    <input type="hidden" name="station_code" value="{{ $preview['input']['station_code'] ?? '' }}">
                    <input type="hidden" name="price_value" value="{{ $preview['input']['price_value'] ?? '' }}">
                    <input type="hidden" name="sold_out_reason" value="{{ $preview['input']['sold_out_reason'] ?? '' }}">
                    <input type="hidden" name="reason" value="{{ $preview['input']['reason'] ?? '' }}">
                    <button class="btn btn-success btn-sm" type="submit">Xác nhận cập nhật ({{ $preview['valid_count'] }} món)</button>
                </form>
            @endif
        </div>
        <div class="table-responsive">
            <table class="table table-sm mb-0">
                <thead><tr><th class="ps-3">SKU</th><th>Tên món</th><th>Trước</th><th>Sau</th><th class="pe-3">Kết quả</th></tr></thead>
                <tbody>
                @foreach($preview['items'] as $item)
                    <tr class="{{ $item['valid'] ? '' : 'table-danger' }}">
                        <td class="ps-3 font-monospace small">{{ $item['sku'] }}</td>
                        <td>{{ $item['name'] }}</td>
                        <td>{{ $item['before'] }}</td>
                        <td class="fw-semibold">{{ $item['after'] }}</td>
                        <td class="pe-3">{{ $item['valid'] ? 'Hợp lệ' : $item['error'] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endif
@endsection
