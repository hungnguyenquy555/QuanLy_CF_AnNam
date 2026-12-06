@extends('layouts.metis')
@section('title', 'Thống kê sử dụng bàn · '.$shop['shop_name'])
@section('topbar', 'Thống kê tỷ lệ sử dụng bàn (C07.13)')

@section('content')
<x-page-header
    title="Thống kê tỷ lệ sử dụng bàn"
    subtitle="Tính trên dữ liệu thực tế từ phiên phục vụ tại bàn (table_sessions) và cấu hình giờ mở cửa."
    :back="['url' => route('c07.index'), 'label' => 'Quay lại lịch đặt bàn']"
/>

<div class="card mb-4">
    <div class="card-body">
        <form method="get" action="{{ route('c07.stats') }}" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small mb-1" for="stats-from">Từ ngày</label>
                <input class="form-control form-control-sm" id="stats-from" type="date" name="from" value="{{ $from }}">
            </div>
            <div class="col-md-3">
                <label class="form-label small mb-1" for="stats-to">Đến ngày</label>
                <input class="form-control form-control-sm" id="stats-to" type="date" name="to" value="{{ $to }}">
            </div>
            <div class="col-md-3">
                <label class="form-label small mb-1" for="stats-area">Khu vực</label>
                <select class="form-select form-select-sm" id="stats-area" name="area_id">
                    <option value="">Tất cả khu vực</option>
                    @foreach($areas as $area)
                        <option value="{{ $area->id }}" @selected((int) $area_id === (int) $area->id)>{{ $area->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3">
                <button class="btn btn-sm btn-primary w-100" type="submit">Xem thống kê</button>
            </div>
        </form>
    </div>
</div>

<div class="stat-strip mb-4">
    <div class="stat">
        <span class="stat-label">Tỷ lệ sử dụng bàn</span>
        <span class="stat-value">{{ $utilization_display }}</span>
    </div>
    <div class="stat">
        <span class="stat-label">Số bàn đang hoạt động</span>
        <span class="stat-value">{{ $tables_count }}</span>
    </div>
    <div class="stat">
        <span class="stat-label">Số phiên phục vụ</span>
        <span class="stat-value">{{ $sessions_count }}</span>
    </div>
    <div class="stat">
        <span class="stat-label">Thời gian có khách / khả dụng</span>
        <span class="stat-value">
            @if($has_data)
                {{ $occupied_minutes }} / {{ $available_minutes }} phút
            @else
                Chưa có dữ liệu
            @endif
        </span>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0">Chi tiết tỷ lệ sử dụng theo từng bàn</h2></div>
            @if(!$has_data && $by_table === [])
                <div class="card-body text-muted small">Chưa có dữ liệu bàn hoặc phiên phục vụ trong khoảng thời gian đã chọn.</div>
            @else
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th class="ps-3">Bàn</th>
                                <th>Khu vực</th>
                                <th class="text-end">Sức chứa</th>
                                <th class="text-end">Số phiên</th>
                                <th class="text-end">Phút có khách</th>
                                <th class="pe-3 text-end">Tỷ lệ sử dụng</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($by_table as $row)
                                <tr>
                                    <td class="ps-3 fw-semibold">{{ $row['table_name'] }}</td>
                                    <td>{{ $row['area_name'] }}</td>
                                    <td class="text-end">{{ $row['capacity'] }}</td>
                                    <td class="text-end">{{ $row['sessions_count'] }}</td>
                                    <td class="text-end">{{ $row['occupied_minutes'] }}</td>
                                    <td class="pe-3 text-end fw-semibold">{{ $row['utilization_display'] }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="text-center text-muted py-3">Chưa có dữ liệu</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0">Tổng hợp lịch đặt bàn trong kỳ</h2></div>
            <div class="card-body">
                @if($bookings_summary['total'] === 0)
                    <div class="small text-muted">Chưa có dữ liệu đặt bàn trong khoảng thời gian này.</div>
                @else
                    <ul class="list-group list-group-flush small">
                        <li class="list-group-item px-0 d-flex justify-content-between"><span>Tổng lịch đặt</span><strong>{{ $bookings_summary['total'] }}</strong></li>
                        <li class="list-group-item px-0 d-flex justify-content-between"><span>Khách đã đến</span><strong>{{ $bookings_summary['arrived'] }}</strong></li>
                        <li class="list-group-item px-0 d-flex justify-content-between"><span>Đã xác nhận</span><strong>{{ $bookings_summary['confirmed'] }}</strong></li>
                        <li class="list-group-item px-0 d-flex justify-content-between"><span>Chờ xác nhận</span><strong>{{ $bookings_summary['pending'] }}</strong></li>
                        <li class="list-group-item px-0 d-flex justify-content-between"><span>Không đến (No-show)</span><strong>{{ $bookings_summary['no_show'] }}</strong></li>
                        <li class="list-group-item px-0 d-flex justify-content-between"><span>Đã hủy</span><strong>{{ $bookings_summary['cancelled'] }}</strong></li>
                        <li class="list-group-item px-0 d-flex justify-content-between"><span>Quán từ chối</span><strong>{{ $bookings_summary['rejected'] }}</strong></li>
                    </ul>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
