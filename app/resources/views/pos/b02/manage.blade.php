@extends('layouts.metis')
@section('title', 'Thiết lập khu vực, bàn & QR · '.$shop['shop_name'])
@section('topbar', 'Quản trị Bàn & Khu vực')

@section('content')
<x-page-header title="Thiết lập khu vực, tầng, bàn & mã QR" subtitle="Tạo khu vực, gán tầng, thêm bàn, chỉnh sơ đồ tọa độ và cấp lại mã QR." :back="['url' => route(\App\Support\StaffMenu::offers(auth()->user(), 'staff.floor') ? 'staff.floor' : 'b02.index'), 'label' => 'Sơ đồ bàn']">
</x-page-header>

<div class="row g-4">
    {{-- B02.01..B02.04: Khu vực & Tầng --}}
    <div class="col-lg-5">
        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-map me-2"></i>Thêm khu vực mới</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('b02.areas.store') }}" class="row g-2">
                    @csrf
                    <div class="col-sm-4">
                        <label class="form-label small" for="area-code">Mã khu vực</label>
                        <input class="form-control form-control-sm" id="area-code" name="code" maxlength="30" placeholder="VD: KV-T1">
                    </div>
                    <div class="col-sm-8">
                        <label class="form-label small" for="area-name">Tên khu vực</label>
                        <input class="form-control form-control-sm" id="area-name" name="name" maxlength="80" required placeholder="Trong nhà, Sân vườn...">
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label small" for="area-floor">Tầng</label>
                        <input class="form-control form-control-sm" id="area-floor" name="floor" maxlength="40" placeholder="Tầng 1">
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label small" for="area-order">Thứ tự hiển thị</label>
                        <input class="form-control form-control-sm" id="area-order" name="sort_order" type="number" min="0" value="0">
                    </div>
                    <div class="col-12">
                        <label class="form-label small" for="area-desc">Mô tả</label>
                        <input class="form-control form-control-sm" id="area-desc" name="description" maxlength="160">
                    </div>
                    <div class="col-12 d-grid">
                        <button type="submit" class="btn btn-sm btn-primary">Thêm khu vực</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0"><i class="bi bi-layers me-2"></i>Danh sách khu vực & tầng</h2>
                <span class="badge text-bg-light border">{{ $areas->count() }} khu vực</span>
            </div>
            <div class="card-body">
                @if($areas->isEmpty())
                    <p class="text-muted mb-0">Chưa có dữ liệu</p>
                @else
                    @foreach($areas as $area)
                        <div class="border rounded p-2 mb-2">
                            <form method="post" action="{{ route('b02.areas.update', $area->id) }}" class="row g-2 align-items-end">
                                @csrf
                                <div class="col-4">
                                    <label class="form-label small mb-0">Mã</label>
                                    <input class="form-control form-control-sm" name="code" value="{{ $area->code }}" maxlength="30">
                                </div>
                                <div class="col-8">
                                    <label class="form-label small mb-0">Tên khu vực</label>
                                    <input class="form-control form-control-sm" name="name" value="{{ $area->name }}" maxlength="80" required>
                                </div>
                                <div class="col-5">
                                    <label class="form-label small mb-0">Tầng</label>
                                    <input class="form-control form-control-sm" name="floor" value="{{ $area->floor }}" maxlength="40" placeholder="Tầng 1">
                                </div>
                                <div class="col-3">
                                    <label class="form-label small mb-0">Thứ tự</label>
                                    <input class="form-control form-control-sm" name="sort_order" type="number" min="0" value="{{ $area->sort_order }}">
                                </div>
                                <div class="col-4 d-flex gap-1">
                                    <button type="submit" class="btn btn-sm btn-outline-primary flex-grow-1">Lưu</button>
                                </div>
                            </form>
                            <div class="d-flex justify-content-between align-items-center mt-2 pt-2 border-top">
                                <span class="badge {{ $area->active ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' }}">
                                    {{ $area->active ? 'Đang sử dụng' : 'Đã ngừng sử dụng' }}
                                </span>
                                <form method="post" action="{{ route('b02.areas.toggle', $area->id) }}">
                                    @csrf
                                    <button type="submit" class="btn btn-sm {{ $area->active ? 'btn-outline-warning' : 'btn-outline-success' }}">
                                        {{ $area->active ? 'Ngừng sử dụng' : 'Kích hoạt lại' }}
                                    </button>
                                </form>
                            </div>
                        </div>
                    @endforeach
                @endif
            </div>
        </div>
    </div>

    {{-- B02.05..B02.09 & B02.17..B02.19: Bàn, tọa độ & mã QR --}}
    <div class="col-lg-7">
        <div class="card mb-4">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-plus-circle me-2"></i>Thêm bàn mới</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('b02.tables.store') }}" class="row g-2 align-items-end">
                    @csrf
                    <div class="col-sm-3">
                        <label class="form-label small" for="t-code">Mã bàn</label>
                        <input class="form-control form-control-sm" id="t-code" name="code" maxlength="30" placeholder="B-01">
                    </div>
                    <div class="col-sm-4">
                        <label class="form-label small" for="t-name">Tên bàn</label>
                        <input class="form-control form-control-sm" id="t-name" name="name" maxlength="40" required placeholder="Bàn 01">
                    </div>
                    <div class="col-sm-3">
                        <label class="form-label small" for="t-area">Khu vực</label>
                        <select class="form-select form-select-sm" id="t-area" name="area_id">
                            <option value="">Chưa xếp khu vực</option>
                            @foreach($areas as $area)
                                <option value="{{ $area->id }}">{{ $area->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-sm-2">
                        <label class="form-label small" for="t-cap">Số ghế</label>
                        <input class="form-control form-control-sm" id="t-cap" name="capacity" type="number" min="1" max="100" value="4">
                    </div>
                    <div class="col-sm-3">
                        <label class="form-label small" for="t-px">Tọa độ X</label>
                        <input class="form-control form-control-sm" id="t-px" name="pos_x" type="number" min="0" value="0">
                    </div>
                    <div class="col-sm-3">
                        <label class="form-label small" for="t-py">Tọa độ Y</label>
                        <input class="form-control form-control-sm" id="t-py" name="pos_y" type="number" min="0" value="0">
                    </div>
                    <div class="col-sm-6 d-grid">
                        <button type="submit" class="btn btn-sm btn-primary">Thêm bàn & cấp QR</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0"><i class="bi bi-grid me-2"></i>Danh sách bàn, sơ đồ vị trí & QR</h2>
                <span class="badge text-bg-light border">{{ $tables->count() }} bàn</span>
            </div>
            <div class="card-body">
                @if($tables->isEmpty())
                    <p class="text-muted mb-0">Chưa có dữ liệu</p>
                @else
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Mã / Tên bàn</th>
                                    <th>Khu vực</th>
                                    <th>Ghế</th>
                                    <th>Tọa độ</th>
                                    <th>QR</th>
                                    <th class="text-end">Thao tác</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($tables as $table)
                                    <tr>
                                        <td>
                                            <a href="{{ route('b02.tables.show', $table->id) }}" class="fw-semibold text-decoration-none">{{ $table->name }}</a>
                                            <div class="small text-muted">{{ $table->code }}</div>
                                        </td>
                                        <td>{{ $table->area_name ?: 'Chưa xếp khu vực' }}</td>
                                        <td>{{ $table->capacity ?: '—' }}</td>
                                        <td>
                                            @if($table->pos_x !== null && $table->pos_y !== null)
                                                ({{ $table->pos_x }}, {{ $table->pos_y }})
                                            @else
                                                —
                                            @endif
                                        </td>
                                        <td>
                                            <div class="btn-group btn-group-sm">
                                                <a class="btn btn-outline-secondary" href="{{ route('b02.tables.qr.print', $table->id) }}" target="_blank">In QR</a>
                                                <a class="btn btn-outline-secondary" href="{{ route('b02.tables.qr.svg', ['id' => $table->id, 'download' => 1]) }}">Tải SVG</a>
                                            </div>
                                        </td>
                                        <td class="text-end">
                                            <div class="d-inline-flex gap-1">
                                                <form method="post" action="{{ route('b02.tables.qr.regenerate', $table->id) }}" onsubmit="return confirm('Thu hồi mã QR cũ và cấp lại mã mới?')">
                                                    @csrf
                                                    <button type="submit" class="btn btn-sm btn-outline-warning">Cấp lại QR</button>
                                                </form>
                                                <form method="post" action="{{ route('b02.tables.toggle', $table->id) }}">
                                                    @csrf
                                                    <button type="submit" class="btn btn-sm btn-outline-secondary">{{ $table->active ? 'Ngừng' : 'Bật' }}</button>
                                                </form>
                                                <form method="post" action="{{ route('b02.tables.delete', $table->id) }}" onsubmit="return confirm('Lưu trữ bàn này?')">
                                                    @csrf
                                                    <button type="submit" class="btn btn-sm btn-outline-danger">Lưu trữ</button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
