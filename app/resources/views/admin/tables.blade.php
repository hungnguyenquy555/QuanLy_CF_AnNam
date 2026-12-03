@extends('layouts.metis')
@section('title', 'Bàn & mã QR · '.$shop['shop_name'])
@section('topbar', 'Bàn & mã QR')
@section('content')
<nav aria-label="breadcrumb">
    <ol class="breadcrumb mb-3">
        <li class="breadcrumb-item"><a href="{{ route('admin.dashboard') }}">Quản trị</a></li>
        <li class="breadcrumb-item active" aria-current="page">Bàn & mã QR</li>
    </ol>
</nav>
<div class="d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3 mb-4">
    <div>
        <h1 class="h3 mb-0">Bàn & mã QR</h1>
        <p class="text-muted mb-0">Thêm bàn, tải mã QR để in và dán tại bàn, tạm ngừng hoặc xóa bàn.</p>
    </div>
    <button class="btn btn-primary" type="button" data-bs-toggle="collapse" data-bs-target="#add-table" aria-expanded="{{ $errors->any() ? 'true' : 'false' }}" aria-controls="add-table">
        <i class="bi bi-plus-lg me-1"></i> Thêm bàn
    </button>
</div>

<div class="collapse {{ $errors->any() ? 'show' : '' }}" id="add-table">
    <div class="card mb-4">
        <div class="card-header"><h2 class="h6 mb-0">Thêm bàn mới</h2></div>
        <div class="card-body">
            <form method="post" action="/admin/tables" class="row g-2 align-items-end">@csrf
                <div class="col-sm-4"><label class="form-label" for="table-name">Tên bàn</label><input class="form-control" id="table-name" name="name" maxlength="40" value="{{ old('name') }}" placeholder="Bàn 01" required></div>
                <div class="col-sm-4"><label class="form-label" for="table-area">Khu vực</label><select class="form-select" id="table-area" name="area_id"><option value="">Chưa xếp khu vực</option>@foreach($areas as $area)<option value="{{ $area->id }}" @selected(old('area_id') == $area->id)>{{ $area->name }}</option>@endforeach</select></div>
                <div class="col-sm-2"><label class="form-label" for="table-capacity">Số chỗ</label><input class="form-control" id="table-capacity" name="capacity" type="number" min="1" max="100" value="{{ old('capacity') }}"></div>
                <div class="col-sm-2 d-grid"><button class="btn btn-primary">Lưu bàn</button></div>
            </form>
        </div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0"><i class="bi bi-map me-2"></i>Khu vực</h2>
        <span class="badge text-bg-light border">{{ $areas->count() }} khu vực</span>
    </div>
    <div class="card-body">
        <form method="post" action="{{ route('admin.areas.store') }}" class="row g-2 align-items-end mb-3">@csrf
            <div class="col-md-4"><label class="form-label small" for="area-name">Tên khu vực</label><input class="form-control form-control-sm" id="area-name" name="name" maxlength="80" required placeholder="Ví dụ: Sân vườn"></div>
            <div class="col-md-6"><label class="form-label small" for="area-description">Mô tả ngắn</label><input class="form-control form-control-sm" id="area-description" name="description" maxlength="160" placeholder="Ngoài trời, cho phép hút thuốc…"></div>
            <div class="col-md-2 d-grid"><button class="btn btn-sm btn-primary">Thêm khu vực</button></div>
        </form>
        <div class="row g-2">
            @foreach($areas as $area)
            @php $areaTableCount = $tables->where('area_id', $area->id)->count(); @endphp
            <div class="col-md-6 col-xl-4">
                <form method="post" action="{{ route('admin.areas.update', $area->id) }}" class="border rounded p-2 h-100">@csrf
                    <div class="d-flex gap-2 mb-2">
                        <input class="form-control form-control-sm" name="name" maxlength="80" value="{{ $area->name }}" required aria-label="Tên khu vực">
                        <input class="form-control form-control-sm" style="max-width:4.5rem" name="sort_order" type="number" min="0" max="1000" value="{{ $area->sort_order }}" aria-label="Thứ tự" title="Thứ tự hiển thị">
                    </div>
                    <input class="form-control form-control-sm mb-2" name="description" maxlength="160" value="{{ $area->description }}" placeholder="Mô tả" aria-label="Mô tả khu vực">
                    <div class="d-flex justify-content-between align-items-center">
                        <small class="text-muted">{{ $areaTableCount }} bàn</small>
                        <span class="d-flex gap-1">
                            <button class="btn btn-sm btn-outline-primary">Lưu</button>
                            <button class="btn btn-sm btn-outline-danger" formaction="{{ route('admin.areas.delete', $area->id) }}" @disabled($areaTableCount > 0) title="{{ $areaTableCount > 0 ? 'Chuyển hết bàn sang khu vực khác trước khi xóa' : 'Xóa khu vực' }}" onclick="return confirm('Xóa khu vực {{ $area->name }}?')">Xóa</button>
                        </span>
                    </div>
                </form>
            </div>
            @endforeach
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Danh sách bàn</h2>
        <span class="badge text-bg-light border">{{ $tables->count() }} bàn</span>
    </div>
    @if($tables->isEmpty())
        <div class="card-body"><div class="empty-state"><i class="bi bi-grid-3x3-gap"></i><strong>Chưa có bàn</strong><span>Bấm “Thêm bàn” để tạo bàn đầu tiên và mã QR của bàn.</span></div></div>
    @else
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th class="ps-3">Bàn</th><th>Khu vực</th><th>Số chỗ</th><th>Mã QR cho khách</th><th>Trạng thái</th><th class="text-end pe-3">Thao tác</th></tr></thead>
            <tbody>
            @foreach($areas->concat([(object) ['id' => null, 'name' => 'Chưa xếp khu vực']]) as $areaGroup)
            @php $areaTables = $tables->where('area_id', $areaGroup->id); @endphp
            @continue($areaTables->isEmpty())
            <tr class="table-light"><th colspan="6" class="ps-3 small text-uppercase text-muted">{{ $areaGroup->name }} · {{ $areaTables->count() }} bàn</th></tr>
            @foreach($areaTables as $table)
                @php $isServing = in_array($table->id, $tableIdsWithOpenSession, true); @endphp
                <tr>
                    <td class="ps-3">
                        <span class="fw-semibold">{{ $table->name }}</span>
                        @if($table->is_demo)<span class="badge bg-warning-subtle text-warning-emphasis ms-1">Mẫu</span>@endif
                    </td>
                    <td>{{ $table->area ?: '—' }}</td>
                    <td>{{ $table->capacity ?: '—' }}</td>
                    <td>
                        <a target="_blank" href="{{ route('qr.menu',$table->qr_token) }}"><i class="bi bi-box-arrow-up-right me-1"></i>Mở menu</a>
                        <span class="text-muted mx-1">·</span>
                        <a target="_blank" href="{{ route('admin.tableQr',$table->id) }}"><i class="bi bi-download me-1"></i>Tải mã QR</a>
                    </td>
                    <td>
                        @if($isServing)
                            <span class="badge bg-warning-subtle text-warning-emphasis">Đang phục vụ</span>
                        @else
                            <span class="badge {{ $table->active ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' }}">{{ $table->active ? 'Đang dùng' : 'Tạm ngừng' }}</span>
                        @endif
                    </td>
                    <td class="pe-3">
                        <div class="d-flex justify-content-end gap-2">
                            <button class="btn btn-sm btn-outline-primary text-nowrap" type="button" data-bs-toggle="collapse" data-bs-target="#edit-table-{{ $table->id }}" aria-expanded="false" aria-controls="edit-table-{{ $table->id }}">Sửa</button>
                            @if($isServing && $table->active)
                                <button type="button" class="btn btn-sm btn-outline-secondary text-nowrap" disabled title="Bàn đang phục vụ, chưa thể tạm ngừng">Tạm ngừng</button>
                            @else
                                <form method="post" action="/admin/tables/{{ $table->id }}/toggle">@csrf <button class="btn btn-sm btn-outline-secondary text-nowrap">{{ $table->active ? 'Tạm ngừng' : 'Bật lại' }}</button></form>
                            @endif
                            @if($isServing)
                                <button type="button" class="btn btn-sm btn-outline-danger text-nowrap" disabled title="Hãy kết thúc phiên phục vụ trước">Xóa</button>
                            @else
                                <form method="post" action="{{ route('admin.tables.delete', $table->id) }}" onsubmit="return confirm('Xóa bàn này khỏi danh sách? Mã QR sẽ ngừng hoạt động; lịch sử đơn vẫn được lưu.')">@csrf <button type="submit" class="btn btn-sm btn-outline-danger text-nowrap" aria-label="Xóa {{ $table->name }}">Xóa</button></form>
                            @endif
                        </div>
                    </td>
                </tr>
                <tr class="collapse" id="edit-table-{{ $table->id }}">
                    <td colspan="6" class="bg-body-tertiary px-3">
                        <form method="post" action="{{ route('admin.tables.update', $table->id) }}" class="row g-2 align-items-end my-1">@csrf
                            <div class="col-sm-4"><label class="form-label small" for="edit-name-{{ $table->id }}">Tên bàn</label><input class="form-control form-control-sm" id="edit-name-{{ $table->id }}" name="name" maxlength="40" value="{{ $table->name }}" required></div>
                            <div class="col-sm-4"><label class="form-label small" for="edit-area-{{ $table->id }}">Khu vực</label><select class="form-select form-select-sm" id="edit-area-{{ $table->id }}" name="area_id"><option value="">Chưa xếp khu vực</option>@foreach($areas as $area)<option value="{{ $area->id }}" @selected($table->area_id == $area->id)>{{ $area->name }}</option>@endforeach</select></div>
                            <div class="col-sm-2"><label class="form-label small" for="edit-capacity-{{ $table->id }}">Số chỗ</label><input class="form-control form-control-sm" id="edit-capacity-{{ $table->id }}" name="capacity" type="number" min="1" max="100" value="{{ $table->capacity }}"></div>
                            <div class="col-sm-2 d-grid"><button class="btn btn-sm btn-primary">Lưu</button></div>
                        </form>
                    </td>
                </tr>
            @endforeach
            @endforeach
            </tbody>
        </table>
    </div>
    @endif
</div>
@endsection
