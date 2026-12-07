@extends('layouts.metis')
@section('title', 'Tạo & Phát hành voucher · '.$shop['shop_name'])
@section('topbar', 'Quản lý voucher (E04)')

@section('content')
<x-page-header
    title="Tạo &amp; Phát hành voucher"
    subtitle="Tạo mã đơn lẻ, tạo hàng loạt theo tiền tố (tối đa 200 mã) hoặc phát hành tự động cho khách hàng đủ điều kiện."
    :back="['url' => route('e04.index'), 'label' => 'Về danh sách voucher']"
/>

<ul class="nav nav-pills mb-3 gap-1">
    <li class="nav-item"><a class="nav-link" href="{{ route('e04.index') }}">Danh sách voucher</a></li>
    <li class="nav-item"><a class="nav-link active" href="{{ route('e04.create') }}">Tạo &amp; Phát hành tự động</a></li>
    <li class="nav-item"><a class="nav-link" href="{{ route('e04.stats') }}">Thống kê &amp; Lịch sử</a></li>
    <li class="nav-item"><a class="nav-link" href="{{ route('e04.unused') }}">Chưa dùng / Sắp hết hạn</a></li>
</ul>

<div class="row g-4">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Tạo 1 mã voucher (E04.01, E04.03–E04.10)</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('e04.store') }}" class="row g-3">
                    @csrf
                    <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <div class="col-md-5">
                        <label class="form-label small" for="v-code">Mã voucher (để trống để tự sinh)</label>
                        <input class="form-control form-control-sm text-uppercase" id="v-code" name="code" maxlength="40" value="{{ old('code') }}" placeholder="VD: ANNAM20">
                    </div>
                    <div class="col-md-7">
                        <label class="form-label small" for="v-name">Tên chương trình <span class="text-danger">*</span></label>
                        <input class="form-control form-control-sm" id="v-name" name="name" maxlength="120" required value="{{ old('name') }}">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="v-type">Loại giảm</label>
                        <select class="form-select form-select-sm" id="v-type" name="type">
                            <option value="percent" @selected(old('type') === 'percent')>Phần trăm (%)</option>
                            <option value="fixed" @selected(old('type') === 'fixed')>Số tiền cố định (VND)</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="v-value">Giá trị giảm <span class="text-danger">*</span></label>
                        <input class="form-control form-control-sm" id="v-value" type="number" name="value" min="1" step="1" required value="{{ old('value') }}">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="v-max">Giảm tối đa (VND)</label>
                        <input class="form-control form-control-sm" id="v-max" type="number" name="max_discount" min="1" step="1" value="{{ old('max_discount') }}">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="v-min">Đơn tối thiểu (VND)</label>
                        <input class="form-control form-control-sm" id="v-min" type="number" name="min_order" min="0" step="1" value="{{ old('min_order', 0) }}">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="v-usage">Tổng lượt dùng</label>
                        <input class="form-control form-control-sm" id="v-usage" type="number" name="usage_limit" min="1" step="1" value="{{ old('usage_limit') }}" placeholder="Không giới hạn">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="v-per-cust">Lượt / khách</label>
                        <input class="form-control form-control-sm" id="v-per-cust" type="number" name="per_customer_limit" min="1" step="1" value="{{ old('per_customer_limit', 1) }}">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small" for="v-starts">Bắt đầu (Asia/Ho_Chi_Minh)</label>
                        <input class="form-control form-control-sm" id="v-starts" type="datetime-local" name="starts_at" value="{{ old('starts_at') }}">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small" for="v-expires">Hết hạn (Asia/Ho_Chi_Minh)</label>
                        <input class="form-control form-control-sm" id="v-expires" type="datetime-local" name="expires_at" value="{{ old('expires_at') }}">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small" for="v-customer">Gán riêng khách hàng</label>
                        <select class="form-select form-select-sm" id="v-customer" name="assigned_customer_id">
                            <option value="">-- Không gán --</option>
                            @foreach($customers as $c)
                                <option value="{{ $c->id }}" @selected((string) old('assigned_customer_id') === (string) $c->id)>{{ $c->code ? $c->code.' - ' : '' }}{{ $c->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small" for="v-segment">Gán nhóm khách hàng</label>
                        <select class="form-select form-select-sm" id="v-segment" name="assigned_segment_id">
                            <option value="">-- Không gán --</option>
                            @foreach($segments as $s)
                                <option value="{{ $s->id }}" @selected((string) old('assigned_segment_id') === (string) $s->id)>{{ $s->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-12">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="v-restore" name="restore_on_cancel" value="1" @checked(old('restore_on_cancel'))>
                            <label class="form-check-label small" for="v-restore">Khôi phục lượt khi hủy hoặc hoàn toàn phần đơn</label>
                        </div>
                    </div>
                    <div class="col-12">
                        <button class="btn btn-primary" type="submit">Tạo voucher</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0">Tạo hàng loạt voucher (E04.02)</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('e04.batch.store') }}" class="row g-3">
                    @csrf
                    <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <div class="col-md-4">
                        <label class="form-label small" for="b-prefix">Tiền tố <span class="text-danger">*</span></label>
                        <input class="form-control form-control-sm text-uppercase" id="b-prefix" name="prefix" maxlength="16" required placeholder="TET26">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="b-qty">Số lượng (1–200) <span class="text-danger">*</span></label>
                        <input class="form-control form-control-sm" id="b-qty" type="number" name="quantity" min="1" max="200" step="1" required value="10">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="b-len">Độ dài mã phụ</label>
                        <input class="form-control form-control-sm" id="b-len" type="number" name="code_length" min="6" max="12" step="1" value="8">
                    </div>
                    <div class="col-md-12">
                        <label class="form-label small" for="b-name">Tên đợt phát hành <span class="text-danger">*</span></label>
                        <input class="form-control form-control-sm" id="b-name" name="name" maxlength="120" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="b-type">Loại giảm</label>
                        <select class="form-select form-select-sm" id="b-type" name="type">
                            <option value="fixed">Số tiền (VND)</option>
                            <option value="percent">Phần trăm (%)</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="b-value">Giá trị <span class="text-danger">*</span></label>
                        <input class="form-control form-control-sm" id="b-value" type="number" name="value" min="1" step="1" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="b-usage">Lượt / mỗi mã</label>
                        <input class="form-control form-control-sm" id="b-usage" type="number" name="usage_limit" min="1" step="1" value="1">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small" for="b-min">Đơn tối thiểu (VND)</label>
                        <input class="form-control form-control-sm" id="b-min" type="number" name="min_order" min="0" step="1" value="0">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small" for="b-expires">Hết hạn</label>
                        <input class="form-control form-control-sm" id="b-expires" type="datetime-local" name="expires_at">
                    </div>
                    <div class="col-12">
                        <button class="btn btn-outline-primary" type="submit">Phát hành hàng loạt</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0">Phát hành voucher tự động (E04.11)</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('e04.auto-issue') }}" class="row g-3">
                    @csrf
                    <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                    <div class="col-md-6">
                        <label class="form-label small" for="a-trigger">Trigger kích hoạt</label>
                        <select class="form-select form-select-sm" id="a-trigger" name="trigger">
                            @foreach($triggers as $key => $label)
                                <option value="{{ $key }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small" for="a-segment">Nhóm khách (khi chọn theo nhóm)</label>
                        <select class="form-select form-select-sm" id="a-segment" name="segment_id">
                            <option value="">-- Chọn nhóm --</option>
                            @foreach($segments as $s)
                                <option value="{{ $s->id }}">{{ $s->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="a-type">Loại giảm</label>
                        <select class="form-select form-select-sm" id="a-type" name="type">
                            <option value="fixed">Số tiền (VND)</option>
                            <option value="percent">Phần trăm (%)</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="a-value">Giá trị <span class="text-danger">*</span></label>
                        <input class="form-control form-control-sm" id="a-value" type="number" name="value" min="1" step="1" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small" for="a-days">Hiệu lực (ngày)</label>
                        <input class="form-control form-control-sm" id="a-days" type="number" name="valid_days" min="1" max="365" value="30">
                    </div>
                    <div class="col-12">
                        <button class="btn btn-outline-success" type="submit">Chạy phát hành tự động (chống trùng)</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection
