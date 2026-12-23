@extends('layouts.metis')
@section('title', 'Mã QR chấm công · '.$shop['shop_name'])
@section('topbar', 'Chấm công bằng mã QR (D06)')

@push('head')
    <meta http-equiv="refresh" content="{{ max(5, $qr['expires_in']) }}">
@endpush

@section('content')
<x-page-header
    title="Mã QR chấm công"
    subtitle="Nhân viên quét mã bằng điện thoại để báo danh. Mã tự đổi sau mỗi {{ $seconds }} giây, ảnh chụp lại không dùng được."
/>

<div class="row g-3">
    <div class="col-lg-5">
        <div class="card text-center">
            <div class="card-body">
                <div class="mx-auto" style="max-width: 22rem">{!! $qr['svg'] !!}</div>
                <div class="h5 mt-3 mb-1"><i class="bi bi-qr-code-scan me-2"></i>Quét để báo danh</div>
                <div class="text-muted small">Mã đổi sau <strong>{{ $qr['expires_in'] }}</strong> giây · trang tự làm mới</div>
                <div class="small text-muted mt-2 text-break">{{ $qr['url'] }}</div>
            </div>
        </div>
    </div>
    <div class="col-lg-7">
        <div class="card">
            <div class="card-header"><i class="bi bi-people me-2"></i>Báo danh hôm nay ({{ now()->format('d/m/Y') }})</div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Nhân viên</th><th>Vào ca</th><th>Ra ca</th><th>Trạng thái</th></tr></thead>
                    <tbody>
                    @forelse($today as $row)
                        <tr>
                            <td>{{ $row->name }}</td>
                            <td>{{ $row->check_in_at ? substr($row->check_in_at, 11, 5) : '—' }}</td>
                            <td>{{ $row->check_out_at ? substr($row->check_out_at, 11, 5) : 'Đang làm' }}</td>
                            <td><span class="badge bg-secondary-subtle text-secondary-emphasis">{{ $statuses[$row->status] ?? $row->status }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="text-center text-muted py-4">Chưa ai báo danh hôm nay.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        <div class="alert alert-info mt-3 mb-0 small">
            <i class="bi bi-info-circle me-1"></i>Hết giờ ca mà nhân viên chưa ra ca, hệ thống tự đóng ca đúng giờ hết ca và tạo yêu cầu "chờ duyệt" để quản lý xác nhận giờ ra thực tế.
        </div>
    </div>
</div>
@endsection
