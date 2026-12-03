@extends('layouts.metis')
@section('title', 'Sơ đồ bàn · '.$shop['shop_name'])
@section('topbar', 'Sơ đồ bàn')
@include('staff.partials.live-refresh')
@section('content')
<x-page-header title="Sơ đồ bàn" subtitle="Màu cho biết bàn đang cần gì. Bấm trạng thái để lọc, bấm vào bàn để xử lý.">
    <a class="btn btn-outline-secondary" href="{{ route('staff.dashboard') }}"><i class="bi bi-cup-hot me-1"></i> Quầy & pha chế</a>
    <button class="btn btn-outline-secondary" type="button" id="sound-toggle"><i class="bi bi-volume-mute me-1"></i> Bật âm báo</button>
</x-page-header>
<div id="live-region">
    @include('staff.partials.floor-board')
</div>
@endsection
