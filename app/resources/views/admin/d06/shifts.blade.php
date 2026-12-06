@extends('layouts.metis')
@section('title', 'Mẫu ca làm việc · '.$shop['shop_name'])
@section('topbar', 'Quản lý mẫu ca làm việc (D06)')
@section('content')
<x-page-header
    title="Quản lý mẫu ca làm việc (D06.01–D06.02)"
    subtitle="Thiết lập giờ bắt đầu, giờ kết thúc, ca qua ngày và thời gian nghỉ giữa ca. Tách biệt hoàn toàn với ca két tiền POS."
    :back="['url' => route('d06.index'), 'label' => 'Về lịch làm việc']"
/>

<div class="card mb-4">
    <div class="card-header"><h2 class="h6 mb-0">Tạo mẫu ca làm việc mới</h2></div>
    <div class="card-body">
        <form method="post" action="{{ route('d06.shifts.store') }}" class="row g-3">
            @csrf
            <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">

            <div class="col-md-2">
                <label class="form-label small" for="shift-code">Mã ca</label>
                <input class="form-control" id="shift-code" name="code" value="{{ old('code') }}" placeholder="Tự sinh nếu trống">
            </div>
            <div class="col-md-3">
                <label class="form-label small" for="shift-name">Tên ca <span class="text-danger">*</span></label>
                <input class="form-control" id="shift-name" name="name" value="{{ old('name') }}" placeholder="VD: Ca đêm 22h–02h" required>
            </div>
            <div class="col-md-2">
                <label class="form-label small" for="shift-start">Giờ bắt đầu <span class="text-danger">*</span></label>
                <input class="form-control" id="shift-start" type="time" name="start_time" value="{{ old('start_time', '08:00') }}" required>
            </div>
            <div class="col-md-2">
                <label class="form-label small" for="shift-end">Giờ kết thúc <span class="text-danger">*</span></label>
                <input class="form-control" id="shift-end" type="time" name="end_time" value="{{ old('end_time', '12:00') }}" required>
            </div>
            <div class="col-md-3">
                <label class="form-label small" for="shift-branch">Cơ sở</label>
                <select class="form-select" id="shift-branch" name="branch_id">
                    @foreach($branches as $br)
                        <option value="{{ $br->id }}" @selected((int) old('branch_id', $branchId ?: $defaultBranchId) === (int) $br->id)>{{ $br->name }}</option>
                    @endforeach
                </select>
            </div>

            <div class="col-md-3">
                <label class="form-label small" for="shift-overnight">Quy tắc qua ngày</label>
                <select class="form-select" id="shift-overnight" name="overnight">
                    <option value="">Tự động nhận diện theo giờ</option>
                    <option value="0" @selected(old('overnight') === '0')>Trong ngày</option>
                    <option value="1" @selected(old('overnight') === '1')>Ca qua ngày (+1 ngày)</option>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small" for="shift-break">Nghỉ giữa ca (phút)</label>
                <input class="form-control" id="shift-break" type="number" min="0" max="480" name="break_minutes" value="{{ old('break_minutes', 0) }}">
            </div>
            <div class="col-md-3 d-grid align-items-end">
                <button class="btn btn-primary mt-md-4" type="submit">
                    <i class="bi bi-plus-lg me-1"></i>Lưu mẫu ca
                </button>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Danh sách mẫu ca làm việc</h2>
        <span class="badge text-bg-light border">{{ $shifts->count() }} mẫu ca</span>
    </div>
    @if($shifts->isEmpty())
        <div class="card-body text-center text-muted py-5">Chưa có dữ liệu mẫu ca làm việc.</div>
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th class="ps-3">Mã / Tên ca</th>
                        <th>Khung giờ</th>
                        <th>Thời lượng tính công</th>
                        <th>Cơ sở</th>
                        <th>Trạng thái</th>
                        <th class="text-end pe-3">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($shifts as $sh)
                        <tr>
                            <td class="ps-3">
                                <div class="fw-semibold">{{ $sh->name }}</div>
                                <small class="text-muted font-monospace">{{ $sh->code }}</small>
                            </td>
                            <td>
                                <span class="font-monospace">{{ $sh->start_hm }} – {{ $sh->end_hm }}</span>
                                @if($sh->overnight)
                                    <span class="badge bg-dark-subtle text-dark-emphasis ms-1">Qua ngày</span>
                                @endif
                            </td>
                            <td>
                                <div>Trước nghỉ: <strong>{{ $sh->gross_minutes }} phút</strong> ({{ \App\Domains\Management\Services\D06_Attendance\AttendanceService::formatHoursFromMinutes($sh->gross_minutes) }} giờ)</div>
                                <small class="text-muted">Nghỉ giữa ca: {{ $sh->break_minutes }}p · Công chuẩn: {{ $sh->net_minutes }}p</small>
                            </td>
                            <td>{{ $sh->branch_name ?? 'Cơ sở chính' }}</td>
                            <td>
                                @if($sh->active)
                                    <span class="badge bg-success-subtle text-success-emphasis">Đang dùng</span>
                                @else
                                    <span class="badge bg-secondary-subtle text-secondary-emphasis">Tạm tắt</span>
                                @endif
                            </td>
                            <td class="text-end pe-3">
                                <div class="d-inline-flex gap-1">
                                    <button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="collapse" data-bs-target="#edit-shift-{{ $sh->id }}">Sửa</button>
                                    <form method="post" action="{{ route('d06.shifts.toggle', $sh->id) }}">
                                        @csrf
                                        <button class="btn btn-sm btn-outline-secondary" type="submit">{{ $sh->active ? 'Tắt' : 'Bật' }}</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                        <tr class="collapse" id="edit-shift-{{ $sh->id }}">
                            <td colspan="6" class="bg-body-tertiary p-3">
                                <form method="post" action="{{ route('d06.shifts.update', $sh->id) }}" class="row g-2 align-items-end">
                                    @csrf
                                    <div class="col-md-2">
                                        <label class="form-label small">Mã ca</label>
                                        <input class="form-control form-control-sm" name="code" value="{{ $sh->code }}" required>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label small">Tên ca</label>
                                        <input class="form-control form-control-sm" name="name" value="{{ $sh->name }}" required>
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label small">Bắt đầu</label>
                                        <input class="form-control form-control-sm" type="time" name="start_time" value="{{ $sh->start_hm }}" required>
                                    </div>
                                    <div class="col-md-2">
                                        <label class="form-label small">Kết thúc</label>
                                        <input class="form-control form-control-sm" type="time" name="end_time" value="{{ $sh->end_hm }}" required>
                                    </div>
                                    <div class="col-md-1">
                                        <label class="form-label small">Nghỉ (p)</label>
                                        <input class="form-control form-control-sm" type="number" min="0" name="break_minutes" value="{{ $sh->break_minutes }}">
                                    </div>
                                    <div class="col-md-2 d-grid">
                                        <button class="btn btn-sm btn-primary" type="submit">Cập nhật</button>
                                    </div>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
