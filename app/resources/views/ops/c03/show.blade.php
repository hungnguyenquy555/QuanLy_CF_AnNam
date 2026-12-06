@extends('layouts.metis')
@section('title', 'Công thức '.$product->name.' · '.$shop['shop_name'])
@section('topbar', 'Công thức pha chế (BOM)')
@section('content')
<x-page-header :title="'Công thức: '.$product->name" subtitle="Mỗi thay đổi tạo bản nháp phiên bản mới; phiên bản đã áp dụng không bị sửa. Định lượng nhập theo đơn vị cơ sở của nguyên liệu." />

@include('ops.c03._nav')

@php
    $fmt = fn (int $milli): string => \App\Domains\Shared\InventoryService::format($milli);
    $dec = fn (int $milli): string => \App\Domains\Shared\InventoryService::milliToDecimal($milli);
    $money = fn (int $vnd): string => number_format($vnd, 0, ',', '.').' ₫';
@endphp

@if($access['manage'])
    <div class="card mb-3">
        <div class="card-header"><h2 class="h6 mb-0">Sao chép công thức từ món / size khác (C03.03)</h2></div>
        <div class="card-body">
            <form method="post" action="{{ route('c03.products.copy', $product->id) }}" class="row g-2 align-items-end">
                @csrf
                <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <div class="col-md-2">
                    <label class="form-label" for="c03-copy-target">Biến thể đích</label>
                    <select class="form-select" id="c03-copy-target" name="product_size_id">
                        <option value="">Công thức chung</option>
                        @foreach($sizes as $size)
                            <option value="{{ $size->id }}">Size {{ $size->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="c03-copy-product">Món nguồn</label>
                    <select class="form-select" id="c03-copy-product" name="source_product_id" required>
                        @foreach($products as $source)
                            <option value="{{ $source->id }}" @selected((int) $source->id === (int) $product->id)>{{ $source->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="c03-copy-size">Size nguồn</label>
                    <select class="form-select" id="c03-copy-size" name="source_size_id">
                        <option value="">Công thức chung</option>
                        @foreach($allSizes as $sourceSize)
                            <option value="{{ $sourceSize->id }}">{{ $products->firstWhere('id', $sourceSize->product_id)->name ?? '' }} — {{ $sourceSize->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="c03-copy-reason">Lý do</label>
                    <input class="form-control" id="c03-copy-reason" name="reason" maxlength="255">
                </div>
                <div class="col-md-auto"><button class="btn btn-outline-primary">Tạo bản nháp từ bản sao</button></div>
            </form>
        </div>
    </div>
@endif

@foreach($variants as $variant)
    @php
        $variantKey = \App\Domains\Operations\Services\C03_Bom\RecipeCostingService::variantKey((int) $product->id, $variant['size_id']);
        $draft = collect($variant['versions'])->firstWhere('status', 'draft');
    @endphp
    <div class="card mb-3">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h2 class="h6 mb-0">{{ $variant['size'] ? 'Size '.$variant['size']->name.' (ghi đè công thức chung theo từng nguyên liệu)' : 'Công thức chung' }}</h2>
            <a class="btn btn-sm btn-outline-secondary" href="{{ route('c03.instructions', ['productId' => $product->id, 'size_id' => $variant['size_id']]) }}">Hướng dẫn pha chế</a>
        </div>
        <div class="card-body">
            <h3 class="h6">Định lượng đang áp dụng</h3>
            @if($variant['live_lines'] === [])
                <div class="empty-state"><strong>Chưa có dữ liệu</strong><span>Biến thể này chưa có công thức.</span></div>
            @else
                <table class="table table-sm mb-3">
                    <thead><tr><th>Nguyên liệu</th><th class="text-end">Định lượng trừ kho</th><th>Hao hụt</th><th>Bao bì mang đi</th><th>Phiên bản</th></tr></thead>
                    <tbody>
                        @foreach($variant['live_lines'] as $line)
                            <tr>
                                <td>{{ $line['name'] }}</td>
                                <td class="text-end">{{ $fmt($line['quantity_milli']) }} {{ $line['unit'] }}</td>
                                <td>{{ bccomp((string) $line['waste_percent'], '0', 2) > 0 ? $line['waste_percent'].'% (hệ số)' : 'Đã gồm' }}</td>
                                <td>{{ $line['takeaway'] ? 'Có' : '—' }}</td>
                                <td>v{{ $line['version'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif

            @if($access['cost'] && isset($estimates[$variantKey]))
                <h3 class="h6">Giá vốn và biên lợi nhuận ước tính (C03.11, C03.12)</h3>
                <table class="table table-sm mb-3">
                    <thead><tr><th>Kênh</th><th class="text-end">Giá bán thuần</th><th class="text-end">Giá vốn ước tính</th><th class="text-end">Biên lợi nhuận</th><th class="text-end">Tỷ lệ</th><th class="text-end">Số phần khả dụng</th></tr></thead>
                    <tbody>
                        @foreach($estimates[$variantKey] as $channel => $estimate)
                            <tr>
                                <td>{{ \App\Domains\Operations\Services\C03_Bom\RecipeCostingService::CHANNELS[$channel] }}</td>
                                <td class="text-end">{{ $money($estimate['net_price']) }}</td>
                                <td class="text-end">{{ $money($estimate['estimated_cost']) }}</td>
                                <td class="text-end">{{ $money($estimate['margin']) }}</td>
                                <td class="text-end">{{ \App\Domains\Operations\Services\C03_Bom\RecipeCostingService::formatBp($estimate['margin_bp']) }}</td>
                                <td class="text-end">{{ $estimate['availability']['portions'] ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <p class="small text-muted">Giá vốn là ước tính theo đơn giá kho hiện tại; giá vốn thực của đơn được chốt lúc tiêu hao nguyên liệu.</p>
            @endif

            <h3 class="h6">Phiên bản (C03.04)</h3>
            @if($variant['versions'] === [])
                <p class="text-muted">Chưa có dữ liệu</p>
            @else
                <table class="table table-sm mb-3">
                    <thead><tr><th>Phiên bản</th><th>Trạng thái</th><th>Lý do</th><th>Duyệt lúc</th><th>Hiệu lực</th><th></th></tr></thead>
                    <tbody>
                        @foreach($variant['versions'] as $version)
                            <tr>
                                <td>v{{ $version['version'] }}</td>
                                <td><span class="badge text-bg-{{ $version['status'] === 'active' ? 'success' : ($version['status'] === 'draft' ? 'warning' : 'secondary') }}">{{ $version['status_label'] }}</span></td>
                                <td>{{ $version['reason'] ?? '—' }}</td>
                                <td>{{ $version['approved_at'] ? \Illuminate\Support\Carbon::parse($version['approved_at'])->format('d/m/Y H:i') : '—' }}</td>
                                <td>{{ $version['effective_at'] ? \Illuminate\Support\Carbon::parse($version['effective_at'])->format('d/m/Y H:i') : '—' }}</td>
                                <td class="text-end text-nowrap">
                                    @if($access['approve'] && in_array($version['status'], ['draft', 'scheduled'], true))
                                        <form method="post" action="{{ route('c03.versions.activate', $version['id']) }}" class="d-inline-flex gap-1">
                                            @csrf
                                            <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                            <input type="datetime-local" class="form-control form-control-sm" name="effective_at" aria-label="Thời điểm hiệu lực">
                                            <button class="btn btn-sm btn-success">Duyệt</button>
                                        </form>
                                    @endif
                                    @if($access['manage'] && $version['status'] === 'draft')
                                        <form method="post" action="{{ route('c03.versions.discard', $version['id']) }}" class="d-inline">
                                            @csrf
                                            <button class="btn btn-sm btn-outline-danger">Hủy nháp</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif

            @if($access['manage'])
                @if($draft)
                    @php $draftLines = $draft['payload']['lines']; @endphp
                    <h3 class="h6">Chỉnh sửa bản nháp v{{ $draft['version'] }} (C03.02, C03.05, C03.10, C03.13, C03.14)</h3>
                    <form method="post" action="{{ route('c03.versions.update', $draft['id']) }}" class="mb-2">
                        @csrf
                        @method('PUT')
                        <table class="table table-sm">
                            <thead><tr><th>Nguyên liệu</th><th>Định lượng (đơn vị cơ sở)</th><th>Cách tính hao hụt</th><th>% hao hụt</th><th>Bao bì mang đi</th></tr></thead>
                            <tbody>
                                @for($i = 0; $i < count($draftLines) + 3; $i++)
                                    @php $line = $draftLines[$i] ?? null; @endphp
                                    <tr>
                                        <td>
                                            <select class="form-select form-select-sm" name="lines[{{ $i }}][ingredient_id]" aria-label="Nguyên liệu">
                                                <option value="">— Chọn —</option>
                                                @foreach($ingredients as $ingredient)
                                                    <option value="{{ $ingredient->id }}" @selected($line && (int) $line['ingredient_id'] === (int) $ingredient->id)>{{ $ingredient->name }} ({{ $ingredient->unit }})</option>
                                                @endforeach
                                            </select>
                                        </td>
                                        <td><input class="form-control form-control-sm" name="lines[{{ $i }}][quantity]" value="{{ $line ? $dec((int) $line['net_milli']) : '' }}" aria-label="Định lượng"></td>
                                        <td>
                                            <select class="form-select form-select-sm" name="lines[{{ $i }}][waste_mode]" aria-label="Cách tính hao hụt">
                                                <option value="included" @selected(! $line || $line['waste_mode'] === 'included')>Định lượng đã gồm hao hụt</option>
                                                <option value="factor" @selected($line && $line['waste_mode'] === 'factor')>Cộng hệ số hao hụt</option>
                                            </select>
                                        </td>
                                        <td><input class="form-control form-control-sm" name="lines[{{ $i }}][waste_percent]" value="{{ $line && $line['waste_mode'] === 'factor' ? $line['waste_percent'] : '' }}" aria-label="Tỷ lệ hao hụt"></td>
                                        <td><input type="hidden" name="lines[{{ $i }}][takeaway]" value="0"><input class="form-check-input" type="checkbox" value="1" name="lines[{{ $i }}][takeaway]" @checked($line && $line['takeaway']) aria-label="Bao bì mang đi"></td>
                                    </tr>
                                @endfor
                            </tbody>
                        </table>
                        <div class="row g-2">
                            <div class="col-md-6">
                                <label class="form-label" for="c03-steps-{{ $draft['id'] }}">Các bước pha chế (mỗi dòng một bước)</label>
                                <textarea class="form-control" id="c03-steps-{{ $draft['id'] }}" name="steps" rows="4">{{ implode("\n", $draft['payload']['steps'] ?? []) }}</textarea>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label" for="c03-sla-{{ $draft['id'] }}">Thời gian chuẩn (giây)</label>
                                <input class="form-control" id="c03-sla-{{ $draft['id'] }}" type="number" min="0" name="sla_seconds" value="{{ $draft['payload']['sla_seconds'] }}">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label" for="c03-station-{{ $draft['id'] }}">Quầy pha chế</label>
                                <input class="form-control" id="c03-station-{{ $draft['id'] }}" name="station_code" maxlength="30" value="{{ $draft['payload']['station_code'] }}">
                            </div>
                            <div class="col-md-2">
                                <label class="form-label" for="c03-reason-{{ $draft['id'] }}">Lý do thay đổi</label>
                                <input class="form-control" id="c03-reason-{{ $draft['id'] }}" name="reason" maxlength="255" value="{{ $draft['reason'] }}">
                            </div>
                        </div>
                        <button class="btn btn-primary mt-2">Lưu bản nháp</button>
                    </form>
                    <form method="post" action="{{ route('c03.versions.media', $draft['id']) }}" enctype="multipart/form-data" class="d-flex gap-2 align-items-center">
                        @csrf
                        <input class="form-control form-control-sm w-auto" type="file" name="file" accept="image/*,video/*" aria-label="Tệp hướng dẫn" required>
                        <button class="btn btn-sm btn-outline-secondary">Đính kèm ảnh / video (C03.15)</button>
                        <span class="small text-muted">{{ count($draft['payload']['media'] ?? []) }} tệp đã đính kèm</span>
                    </form>
                @else
                    <form method="post" action="{{ route('c03.products.drafts.store', $product->id) }}">
                        @csrf
                        <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                        <input type="hidden" name="product_size_id" value="{{ $variant['size_id'] }}">
                        <input type="hidden" name="start_from_live" value="1">
                        <button class="btn btn-outline-primary">{{ $variant['live_lines'] === [] ? 'Tạo công thức (bản nháp)' : 'Tạo phiên bản mới để chỉnh sửa' }}</button>
                    </form>
                @endif
            @endif
        </div>
    </div>
@endforeach
@endsection
