@extends('layouts.metis')
@section('title', 'Công thức pha chế · '.$shop['shop_name'])
@section('topbar', 'Công thức pha chế (BOM)')
@section('content')
<x-page-header title="Công thức pha chế (BOM)" subtitle="Định lượng theo biến thể, topping, lựa chọn của khách, bán thành phẩm, giá vốn ước tính và khả năng cung ứng." />

@include('ops.c03._nav')

@php
    $ingredientNames = $ingredients->pluck('name', 'id');
    $ingredientUnits = $ingredients->pluck('unit', 'id');
    $fmt = fn (int $milli): string => \App\Domains\Shared\InventoryService::format($milli);
@endphp

<div class="card mb-3">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Công thức theo sản phẩm / size</h2>
        @if($access['cost'])
            <form method="post" action="{{ route('c03.costs.recalculate') }}">
                @csrf
                <button class="btn btn-sm btn-outline-primary">Tính lại giá vốn dự kiến</button>
            </form>
        @endif
    </div>
    <div class="card-body p-0">
        @if($variants === [])
            <div class="empty-state"><strong>Chưa có dữ liệu</strong><span>Chưa có sản phẩm nào.</span></div>
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Sản phẩm</th><th>Biến thể</th><th>Phiên bản áp dụng</th>
                            @if($access['quantities'])<th class="text-end">Số nguyên liệu</th><th class="text-end">Số phần khả dụng</th>@endif
                            @if($access['cost'])<th class="text-end">Giá vốn dự kiến</th>@endif
                            <th>Chờ duyệt</th><th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($variants as $variant)
                            <tr>
                                <td>{{ $variant['product']->name }}</td>
                                <td>{{ $variant['size'] ? 'Size '.$variant['size']->name : 'Công thức chung' }}</td>
                                <td>{{ $variant['version'] ? 'v'.$variant['version'] : '—' }}</td>
                                @if($access['quantities'])
                                    <td class="text-end">{{ $variant['line_count'] }}</td>
                                    <td class="text-end">{{ array_key_exists($variant['key'], $availability) && $availability[$variant['key']] !== null ? number_format($availability[$variant['key']], 0, ',', '.') : '—' }}</td>
                                @endif
                                @if($access['cost'])
                                    <td class="text-end">
                                        @if(isset($costSnapshots[$variant['key']]))
                                            {{ number_format((int) $costSnapshots[$variant['key']]['cost'], 0, ',', '.') }} ₫
                                            @if(($costSnapshots[$variant['key']]['previous'] ?? null) !== null && (int) $costSnapshots[$variant['key']]['previous'] !== (int) $costSnapshots[$variant['key']]['cost'])
                                                <small class="text-muted d-block">trước: {{ number_format((int) $costSnapshots[$variant['key']]['previous'], 0, ',', '.') }} ₫</small>
                                            @endif
                                        @else
                                            —
                                        @endif
                                    </td>
                                @endif
                                <td>
                                    @forelse($variant['pending'] as $pending)
                                        <span class="badge text-bg-warning">v{{ $pending['version'] }} · {{ $pending['status_label'] }}</span>
                                    @empty
                                        —
                                    @endforelse
                                </td>
                                <td class="text-end text-nowrap">
                                    @if($access['quantities'] && ! $variant['size'])
                                        <a class="btn btn-sm btn-outline-primary" href="{{ route('c03.products.show', $variant['product']->id) }}">Chi tiết</a>
                                    @endif
                                    @if($access['instructions'] && $variant['line_count'] > 0)
                                        <a class="btn btn-sm btn-outline-secondary" href="{{ route('c03.instructions', ['productId' => $variant['product']->id, 'size_id' => $variant['size']->id ?? null]) }}">Hướng dẫn</a>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>

@if($access['quantities'])
    <div class="card mb-3">
        <div class="card-header"><h2 class="h6 mb-0">Định lượng topping (C03.07)</h2></div>
        <div class="card-body p-0">
            @if($toppings->isEmpty())
                <div class="empty-state"><strong>Chưa có dữ liệu</strong><span>Chưa có topping nào.</span></div>
            @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th>Topping</th><th>Định lượng hiện tại</th>@if($access['manage'])<th>Cập nhật</th>@endif</tr></thead>
                        <tbody>
                            @foreach($toppings as $topping)
                                @php $lines = $toppingLines->get($topping->id, collect()); @endphp
                                <tr>
                                    <td>{{ $topping->name }} <small class="text-muted">({{ $topping->product_name }})</small></td>
                                    <td>
                                        @forelse($lines as $line)
                                            <div>{{ $ingredientNames[$line->ingredient_id] ?? '#'.$line->ingredient_id }}: {{ $fmt((int) $line->quantity_milli) }} {{ $ingredientUnits[$line->ingredient_id] ?? '' }}</div>
                                        @empty
                                            <span class="text-muted">Chưa có dữ liệu</span>
                                        @endforelse
                                    </td>
                                    @if($access['manage'])
                                        <td>
                                            <form method="post" action="{{ route('c03.toppings.save', $topping->id) }}" class="d-flex flex-column gap-1">
                                                @csrf
                                                @for($i = 0; $i < max(2, $lines->count() + 1); $i++)
                                                    @php $line = $lines->values()->get($i); @endphp
                                                    <div class="d-flex gap-1">
                                                        <select class="form-select form-select-sm" name="lines[{{ $i }}][ingredient_id]" aria-label="Nguyên liệu">
                                                            <option value="">— Nguyên liệu —</option>
                                                            @foreach($ingredients as $ingredient)
                                                                <option value="{{ $ingredient->id }}" @selected($line && (int) $line->ingredient_id === (int) $ingredient->id)>{{ $ingredient->name }} ({{ $ingredient->unit }})</option>
                                                            @endforeach
                                                        </select>
                                                        <input class="form-control form-control-sm" name="lines[{{ $i }}][quantity]" value="{{ $line ? \App\Domains\Shared\InventoryService::milliToDecimal((int) $line->quantity_milli) : '' }}" placeholder="Lượng" aria-label="Định lượng">
                                                    </div>
                                                @endfor
                                                <button class="btn btn-sm btn-primary align-self-start">Lưu</button>
                                            </form>
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-header"><h2 class="h6 mb-0">Định lượng theo lựa chọn của khách (C03.08)</h2></div>
        <div class="card-body p-0">
            @if($optionValues->isEmpty())
                <div class="empty-state"><strong>Chưa có dữ liệu</strong><span>Chưa có nhóm lựa chọn nào.</span></div>
            @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th>Nhóm</th><th>Lựa chọn</th><th>Chênh lệch nguyên liệu</th>@if($access['manage'])<th>Cập nhật (số âm = giảm)</th>@endif</tr></thead>
                        <tbody>
                            @foreach($optionValues as $option)
                                <tr>
                                    <td>{{ $option->group_name }}</td>
                                    <td>{{ $option->name }}</td>
                                    <td>
                                        @if($option->ingredient_id && (int) $option->quantity_milli !== 0)
                                            {{ $ingredientNames[$option->ingredient_id] ?? '#'.$option->ingredient_id }}: {{ (int) $option->quantity_milli > 0 ? '+' : '' }}{{ $fmt((int) $option->quantity_milli) }} {{ $ingredientUnits[$option->ingredient_id] ?? '' }}
                                        @else
                                            <span class="text-muted">Không đổi</span>
                                        @endif
                                    </td>
                                    @if($access['manage'])
                                        <td>
                                            <form method="post" action="{{ route('c03.options.save', $option->id) }}" class="d-flex gap-1">
                                                @csrf
                                                <select class="form-select form-select-sm" name="ingredient_id" aria-label="Nguyên liệu">
                                                    <option value="">— Không đổi —</option>
                                                    @foreach($ingredients as $ingredient)
                                                        <option value="{{ $ingredient->id }}" @selected((int) $option->ingredient_id === (int) $ingredient->id)>{{ $ingredient->name }} ({{ $ingredient->unit }})</option>
                                                    @endforeach
                                                </select>
                                                <input class="form-control form-control-sm" name="quantity" value="{{ $option->ingredient_id ? \App\Domains\Shared\InventoryService::milliToDecimal((int) $option->quantity_milli) : '' }}" placeholder="VD: -5" aria-label="Lượng chênh lệch">
                                                <button class="btn btn-sm btn-primary">Lưu</button>
                                            </form>
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-header"><h2 class="h6 mb-0">Công thức bán thành phẩm (C03.09)</h2></div>
        <div class="card-body">
            @if($semiFinished->isEmpty())
                <div class="empty-state"><strong>Chưa có dữ liệu</strong><span>Chưa có nguyên liệu nào được đánh dấu bán thành phẩm (khai báo ở màn Nguyên vật liệu).</span></div>
            @else
                @foreach($semiFinished as $semi)
                    @php $formula = $semiFormulas[(string) $semi->id] ?? null; $components = array_values((array) ($formula['components'] ?? [])); @endphp
                    <div class="border rounded p-2 mb-2">
                        <strong>{{ $semi->name }}</strong>
                        @if($formula)
                            <span class="text-muted">— ra {{ $fmt((int) $formula['yield_milli']) }} {{ $semi->unit }} từ:
                                @foreach($components as $component)
                                    {{ $ingredientNames[$component['ingredient_id']] ?? '#'.$component['ingredient_id'] }} {{ $fmt((int) $component['quantity_milli']) }} {{ $ingredientUnits[$component['ingredient_id']] ?? '' }}@if(! $loop->last), @endif
                                @endforeach
                            </span>
                        @else
                            <span class="text-muted">— Chưa có dữ liệu</span>
                        @endif
                        @if($access['manage'])
                            <form method="post" action="{{ route('c03.semi.save', $semi->id) }}" class="row g-1 mt-1">
                                @csrf
                                <div class="col-md-2"><input class="form-control form-control-sm" name="yield_quantity" value="{{ $formula ? \App\Domains\Shared\InventoryService::milliToDecimal((int) $formula['yield_milli']) : '' }}" placeholder="Sản lượng ({{ $semi->unit }})" aria-label="Sản lượng đầu ra" required></div>
                                @for($i = 0; $i < max(2, count($components) + 1); $i++)
                                    <div class="col-md-3 d-flex gap-1">
                                        <select class="form-select form-select-sm" name="components[{{ $i }}][ingredient_id]" aria-label="Thành phần">
                                            <option value="">— Thành phần —</option>
                                            @foreach($ingredients as $ingredient)
                                                @continue((int) $ingredient->id === (int) $semi->id)
                                                <option value="{{ $ingredient->id }}" @selected(isset($components[$i]) && (int) $components[$i]['ingredient_id'] === (int) $ingredient->id)>{{ $ingredient->name }}</option>
                                            @endforeach
                                        </select>
                                        <input class="form-control form-control-sm" name="components[{{ $i }}][quantity]" value="{{ isset($components[$i]) ? \App\Domains\Shared\InventoryService::milliToDecimal((int) $components[$i]['quantity_milli']) : '' }}" placeholder="Lượng" aria-label="Lượng thành phần">
                                    </div>
                                @endfor
                                <div class="col-md-auto"><button class="btn btn-sm btn-primary">Lưu</button></div>
                            </form>
                        @endif
                    </div>
                @endforeach
            @endif
        </div>
    </div>
@endif
@endsection
