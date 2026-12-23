@extends('layouts.metis')
@section('title', 'Chấm công của tôi · '.$shop['shop_name'])
@section('topbar', 'Chấm công của tôi')

@section('content')
<x-page-header title="Chấm công của tôi" subtitle="Xin chào {{ $actor->name }}. Quét mã QR ở quầy để báo danh khi đến quán." />

<div class="row g-3">
    <div class="col-lg-5">
        <div class="card mb-3">
            <div class="card-body text-center vstack gap-2">
                @if($open)
                    <span class="badge bg-success fs-6 align-self-center"><i class="bi bi-check-circle me-1"></i>Đã báo danh</span>
                    <div class="h3 mb-0">{{ substr($open->check_in_at, 11, 5) }}</div>
                    <div class="text-muted small">Đang trong ca từ {{ date('H:i d/m/Y', strtotime($open->check_in_at)) }}</div>
                    <form method="post" action="{{ route('d06.attendance.check-out') }}" onsubmit="return confirm('Ra ca ngay bây giờ?')">@csrf
                        <button class="btn btn-outline-danger w-100"><i class="bi bi-box-arrow-right me-1"></i>Ra ca</button>
                    </form>
                    <div class="form-text">Quên ra ca thì hệ thống tự đóng ca đúng giờ hết ca và gửi quản lý xác nhận.</div>
                @else
                    <span class="badge bg-secondary fs-6 align-self-center">Chưa báo danh</span>
                    <div class="text-muted">Quét mã QR trên màn hình quầy bằng điện thoại để báo danh.</div>
                @endif
            </div>
        </div>
        <div class="card">
            <div class="card-header"><i class="bi bi-calendar-day me-2"></i>Ca hôm nay</div>
            <ul class="list-group list-group-flush">
                @forelse($shifts as $shift)
                    <li class="list-group-item d-flex justify-content-between"><span>{{ $shift->name }}</span><strong>{{ substr($shift->start_time, 0, 5) }} – {{ substr($shift->end_time, 0, 5) }}</strong></li>
                @empty
                    <li class="list-group-item text-muted">Hôm nay bạn chưa được xếp ca.</li>
                @endforelse
            </ul>
        </div>
    </div>
    <div class="col-lg-7">
        <div class="card">
            <div class="card-header"><i class="bi bi-clock-history me-2"></i>10 lần chấm công gần nhất</div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Ngày</th><th>Vào</th><th>Ra</th><th class="text-end">Giờ công</th><th>Trạng thái</th></tr></thead>
                    <tbody>
                    @forelse($recent as $row)
                        <tr>
                            <td>{{ date('d/m', strtotime($row->work_date)) }}</td>
                            <td>{{ $row->check_in_at ? substr($row->check_in_at, 11, 5) : '—' }}</td>
                            <td>{{ $row->check_out_at ? substr($row->check_out_at, 11, 5) : 'Đang làm' }}</td>
                            <td class="text-end">{{ intdiv((int) $row->minutes, 60) }}h{{ str_pad((string) ((int) $row->minutes % 60), 2, '0', STR_PAD_LEFT) }}</td>
                            <td>
                                <span class="badge bg-secondary-subtle text-secondary-emphasis">{{ $statuses[$row->status] ?? $row->status }}</span>
                                @if(($row->meta['late_minutes'] ?? 0) > 0)<span class="small text-warning-emphasis">muộn {{ $row->meta['late_minutes'] }}′</span>@endif
                                @if($row->pending_reason !== null)<div class="small text-muted">{{ str_starts_with((string) $row->pending_reason, 'Hệ thống tự đóng ca') ? 'Tự đóng ca · chờ quản lý xác nhận' : 'Chờ quản lý duyệt điều chỉnh' }}</div>@endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="text-center text-muted py-4">Chưa có lần chấm công nào.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection
