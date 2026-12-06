@extends('layouts.metis')
@section('title', 'Hướng dẫn pha chế · '.$shop['shop_name'])
@section('topbar', 'Hướng dẫn pha chế')
@section('content')
<x-page-header :title="'Hướng dẫn pha chế: '.$guide['product']['name']" :subtitle="$guide['version'] ? 'Theo công thức v'.$guide['version'] : 'Chưa có công thức được duyệt'" />

@if($errors->any())
    <div class="alert alert-danger">
        @foreach($errors->all() as $error)
            <div>{{ $error }}</div>
        @endforeach
    </div>
@endif

@if($sizes->isNotEmpty())
    <ul class="nav page-tabs mb-3">
        <li class="nav-item"><a class="nav-link {{ $guide['product_size_id'] === null ? 'active' : '' }}" href="{{ route('c03.instructions', $guide['product']['id']) }}">Công thức chung</a></li>
        @foreach($sizes as $size)
            <li class="nav-item"><a class="nav-link {{ $guide['product_size_id'] === (int) $size->id ? 'active' : '' }}" href="{{ route('c03.instructions', ['productId' => $guide['product']['id'], 'size_id' => $size->id]) }}">Size {{ $size->name }}</a></li>
        @endforeach
    </ul>
@endif

<div class="row g-3">
    <div class="col-md-7">
        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0">Các bước</h2></div>
            <div class="card-body">
                @if($guide['steps'] === [])
                    <div class="empty-state"><strong>Chưa có dữ liệu</strong><span>Chưa có hướng dẫn cho món này.</span></div>
                @else
                    <ol class="mb-0">
                        @foreach($guide['steps'] as $step)
                            <li>{{ $step }}</li>
                        @endforeach
                    </ol>
                @endif
                <p class="small text-muted mt-2 mb-0">
                    Thời gian chuẩn: {{ $guide['sla_seconds'] !== null ? intdiv($guide['sla_seconds'], 60).' phút '.($guide['sla_seconds'] % 60).' giây' : '—' }}
                    · Quầy: {{ $guide['station_code'] ?? '—' }}
                </p>
            </div>
        </div>
        @if($guide['media'] !== [])
            <div class="card mt-3">
                <div class="card-header"><h2 class="h6 mb-0">Ảnh / video hướng dẫn</h2></div>
                <div class="card-body">
                    @foreach($guide['media'] as $media)
                        <div><a href="{{ route('c03.versions.media.show', ['versionId' => $guide['version_id'], 'index' => $media['index']]) }}" target="_blank" rel="noopener">{{ $media['name'] }}</a></div>
                    @endforeach
                </div>
            </div>
        @endif
    </div>
    @if($canQuantities)
        <div class="col-md-5">
            <div class="card">
                <div class="card-header"><h2 class="h6 mb-0">Định lượng</h2></div>
                <div class="card-body p-0">
                    @if($guide['lines'] === [])
                        <div class="empty-state"><strong>Chưa có dữ liệu</strong><span>Chưa có định lượng.</span></div>
                    @else
                        <table class="table table-sm mb-0">
                            <tbody>
                                @foreach($guide['lines'] as $line)
                                    <tr><td>{{ $line['name'] }}@if($line['takeaway']) <small class="text-muted">(mang đi)</small>@endif</td><td class="text-end">{{ \App\Domains\Shared\InventoryService::format($line['quantity_milli']) }} {{ $line['unit'] }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </div>
            </div>
        </div>
    @endif
</div>
@endsection
