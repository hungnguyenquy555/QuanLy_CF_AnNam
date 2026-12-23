@extends('layouts.metis')
@section('title', 'Nhập khách hàng · '.$shop['shop_name'])
@section('topbar', 'Nhập danh sách khách')

@section('content')
<x-page-header
    title="Nhập danh sách khách hàng"
    subtitle="Trong Excel chọn Lưu thành → CSV UTF-8. Cột bắt buộc: Họ tên, Email; tùy chọn: Số điện thoại, Ngày sinh, Nhãn (phân cách bằng |). Khách nhập từ file mặc định KHÔNG đồng ý nhận quảng cáo."
/>

@include('crm.e01._nav')

<div class="card mb-4">
    <div class="card-header"><h2 class="h6 mb-0">Bước 1 · Kiểm tra file</h2></div>
    <div class="card-body">
        <form method="post" action="{{ route('e01.import.preview') }}" enctype="multipart/form-data" class="row g-2 align-items-end">
            @csrf
            <div class="col-md-6"><input class="form-control" type="file" name="file" accept=".csv,text/csv" required aria-label="File CSV"></div>
            <div class="col-md-4"><div class="form-check small"><input class="form-check-input" type="checkbox" id="i-purpose" name="birthday_purpose" value="1"><label class="form-check-label" for="i-purpose">Khách trong file đã đồng ý cho ngày sinh (ưu đãi sinh nhật)</label></div></div>
            <div class="col-md-2"><button class="btn btn-outline-primary w-100" type="submit">Xem trước</button></div>
        </form>
    </div>
</div>

@if($preview)
<div class="card mb-4">
    <div class="card-header"><h2 class="h6 mb-0">Kết quả kiểm tra: {{ $preview['summary']['ok'] }} hợp lệ · {{ $preview['summary']['duplicate'] }} trùng · {{ $preview['summary']['error'] }} lỗi</h2></div>
    @foreach($preview['warnings'] as $warning)<div class="alert alert-warning m-3 mb-0 py-2 small">{{ $warning }}</div>@endforeach
    @if(empty($preview['rows']))
        <div class="card-body text-center text-muted"><strong>Chưa có dữ liệu</strong></div>
    @else
        <div class="table-responsive">
            <table class="table table-sm mb-0">
                <thead><tr><th class="ps-3">Dòng</th><th>Họ tên</th><th>Email</th><th>SĐT</th><th>Ngày sinh</th><th>Kết quả</th></tr></thead>
                <tbody>
                @foreach($preview['rows'] as $row)
                    <tr>
                        <td class="ps-3">{{ $row['line'] }}</td>
                        <td>{{ $row['name'] }}</td>
                        <td class="small">{{ $row['email'] }}</td>
                        <td class="small">{{ $row['phone'] ?? '—' }}</td>
                        <td class="small">{{ \App\Support\VnDate::show($row['birthday'] ?? null) }}</td>
                        <td class="small">
                            @if($row['status'] === 'ok')<span class="badge bg-success-subtle text-success-emphasis">Hợp lệ</span>
                            @elseif($row['status'] === 'duplicate')<span class="badge bg-warning-subtle text-warning-emphasis">Trùng</span>
                            @else<span class="badge bg-danger-subtle text-danger-emphasis">Lỗi</span>@endif
                            {{ implode(' ', $row['errors']) }}
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

<div class="card">
    <div class="card-header"><h2 class="h6 mb-0">Bước 2 · Nhập các dòng hợp lệ</h2></div>
    <div class="card-body">
        <form method="post" action="{{ route('e01.import.commit') }}" enctype="multipart/form-data" class="row g-2 align-items-end">
            @csrf
            <input type="hidden" name="request_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
            @if($keepBirthdays)<input type="hidden" name="birthday_purpose" value="1">@endif
            <div class="col-md-8"><input class="form-control" type="file" name="file" accept=".csv,text/csv" required aria-label="Chọn lại đúng file đã kiểm tra"><div class="small text-muted">Chọn lại đúng file vừa kiểm tra.</div></div>
            <div class="col-md-4"><button class="btn btn-primary w-100" type="submit">Nhập {{ $preview['summary']['ok'] }} khách hợp lệ</button></div>
        </form>
    </div>
</div>
@endif
@endsection
