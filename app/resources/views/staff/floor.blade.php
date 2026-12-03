@extends('layouts.metis')
@section('title', 'Sơ đồ bàn · '.$shop['shop_name'])
@section('topbar', 'Sơ đồ bàn')
@include('staff.partials.live-refresh')
@section('content')
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3 mb-4">
    <div>
        <h1 class="h3 mb-0">Sơ đồ bàn</h1>
        <p class="text-muted mb-0">Toàn bộ bàn theo khu vực, màu thể hiện việc cần làm · bấm vào trạng thái để lọc, bấm vào bàn để xử lý.</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-outline-secondary" href="{{ route('staff.dashboard') }}"><i class="bi bi-cup-hot me-1"></i> Quầy & pha chế</a>
        <button class="btn btn-outline-secondary" type="button" id="sound-toggle"><i class="bi bi-volume-mute me-1"></i> Bật âm báo</button>
    </div>
</div>
<div id="live-region">
    @include('staff.partials.floor-board')
</div>
@endsection
