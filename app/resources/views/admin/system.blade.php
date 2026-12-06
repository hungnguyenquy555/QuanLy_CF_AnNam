@extends('layouts.metis')
@section('title', 'Hệ thống · '.$shop['shop_name'])
@section('topbar', 'Hệ thống')
@section('content')
<x-page-header title="Hệ thống" subtitle="Phân quyền, chi nhánh, thông báo, tích hợp, tài liệu và bản sao lưu." />

<ul class="nav nav-pills gap-2 mb-3 flex-wrap">
    <li class="nav-item"><button class="nav-link active" data-bs-toggle="pill" data-bs-target="#auth" type="button">Xác thực & quyền</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#thong-bao" type="button">Thông báo</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#tich-hop" type="button">Tích hợp</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#tai-lieu" type="button">Tài liệu</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#sao-luu" type="button">Sao lưu</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="pill" data-bs-target="#ai" type="button">AI nội bộ</button></li>
</ul>

<div class="tab-content">
    <div class="tab-pane fade show active" id="auth">
        <div class="row g-3">
            <div class="col-lg-8">
                <div class="card mb-3"><div class="card-header"><h2 class="h6 mb-0">Ma trận phân quyền nhân viên</h2></div><div class="card-body">
                    <form method="post" action="{{ route('admin.system.permissions') }}">@csrf
                        <div class="table-responsive"><table class="table table-sm align-middle mb-3"><thead><tr><th class="ps-2">Quyền</th><th class="text-center">Thu ngân</th><th class="text-center">Pha chế</th></tr></thead><tbody>
                        @foreach($permissionCatalog as $key => $label)
                            @php $cash = (bool) ($permissions['cashier|'.$key]->allowed ?? false); $bar = (bool) ($permissions['barista|'.$key]->allowed ?? false); @endphp
                            <tr><td class="ps-2">{{ $label }}</td><td class="text-center"><input type="checkbox" name="allowed[]" value="cashier|{{ $key }}" @checked($cash)></td><td class="text-center"><input type="checkbox" name="allowed[]" value="barista|{{ $key }}" @checked($bar)></td></tr>
                        @endforeach
                        </tbody></table></div>
                        <button class="btn btn-primary">Lưu phân quyền</button>
                    </form>
                </div></div>
            </div>
            <div class="col-lg-4">
                <div class="card mb-3"><div class="card-header"><h2 class="h6 mb-0">Xác thực 2 lớp</h2></div><div class="card-body"><p class="text-muted small mb-2">Chủ quán và nhân viên có thể bật TOTP hoặc email trong mục tài khoản.</p><a class="btn btn-outline-primary w-100" href="{{ route('account.two-factor') }}">Quản lý xác thực của tôi</a></div></div>
                <div class="card"><div class="card-header"><h2 class="h6 mb-0">Chi nhánh</h2></div><div class="card-body">
                    <form method="post" action="{{ route('admin.system.branches') }}" class="mb-3">@csrf
                        <div class="mb-2"><input class="form-control" name="name" placeholder="Tên chi nhánh" maxlength="120" required></div>
                        <div class="mb-2"><input class="form-control" name="code" placeholder="Mã chi nhánh" maxlength="30" pattern="[A-Za-z0-9_-]+" required></div>
                        <div class="mb-2"><input class="form-control" name="address" placeholder="Địa chỉ" maxlength="255"></div>
                        <div class="mb-2"><input class="form-control" name="phone" placeholder="Điện thoại" maxlength="30"></div>
                        <button class="btn btn-outline-primary w-100">Thêm chi nhánh</button>
                    </form>
                    @foreach($branches as $branch)<div class="d-flex justify-content-between border-top pt-2 mt-2"><strong>{{ $branch->name }}</strong><code>{{ $branch->code }}</code></div>@endforeach
                </div></div>
            </div>
        </div>
    </div>

    <div class="tab-pane fade" id="thong-bao">
        <div class="row g-3"><div class="col-lg-5"><div class="card"><div class="card-header"><h2 class="h6 mb-0">Tạo thông báo</h2></div><div class="card-body"><form method="post" action="{{ route('admin.system.notifications') }}">@csrf
            <div class="mb-2"><input class="form-control" name="title" maxlength="160" placeholder="Tiêu đề" required></div>
            <div class="mb-2"><textarea class="form-control" name="message" maxlength="500" rows="3" placeholder="Nội dung" required></textarea></div>
            <div class="mb-2"><select class="form-select" name="level"><option value="info">Thông tin</option><option value="warning">Cảnh báo</option><option value="danger">Quan trọng</option><option value="success">Thành công</option></select></div>
            <div class="mb-3"><input class="form-control" name="link" maxlength="255" placeholder="Liên kết tùy chọn"></div>
            <button class="btn btn-primary w-100">Gửi thông báo chung</button>
        </form></div></div></div><div class="col-lg-7"><div class="card"><div class="card-header"><h2 class="h6 mb-0">Thông báo gần đây</h2></div><div class="table-responsive"><table class="table align-middle mb-0"><tbody>@foreach($notifications as $notification)<tr><td class="ps-3"><strong>{{ $notification->title }}</strong><div class="small">{{ $notification->message }}</div></td><td>{{ $notification->read_at ? 'Đã đọc' : 'Chưa đọc' }}</td></tr>@endforeach</tbody></table></div></div></div></div>
    </div>

    <div class="tab-pane fade" id="tich-hop">
        <div class="row g-3"><div class="col-lg-5"><div class="card"><div class="card-header"><h2 class="h6 mb-0">Cấu hình tích hợp</h2></div><div class="card-body"><form method="post" action="{{ route('admin.system.integrations') }}">@csrf
            <div class="mb-2"><select class="form-select" name="kind"><option value="payment">Thanh toán</option><option value="bank">Ngân hàng</option><option value="messaging">Nhắn tin/Zalo</option><option value="accounting">Kế toán</option><option value="other">Khác</option></select></div>
            <div class="mb-2"><input class="form-control" name="name" maxlength="120" placeholder="Tên tích hợp" required></div>
            <div class="mb-2"><input class="form-control" name="endpoint" type="url" maxlength="300" placeholder="https://api.example.com"></div>
            <div class="mb-2"><input class="form-control" name="secret" type="password" maxlength="500" placeholder="Khóa bí mật (không lưu nguyên văn)"></div>
            <div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="active" value="1" id="integration-active"><label class="form-check-label" for="integration-active">Bật tích hợp</label></div>
            <button class="btn btn-primary w-100">Lưu cấu hình</button>
        </form></div></div></div><div class="col-lg-7"><div class="card"><div class="card-header"><h2 class="h6 mb-0">Tích hợp đã cấu hình</h2></div><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th class="ps-3">Tên</th><th>Loại</th><th>Trạng thái</th></tr></thead><tbody>@foreach($integrations as $integration)<tr><td class="ps-3">{{ $integration->name }}</td><td>{{ $integration->kind }}</td><td>{{ $integration->active ? 'Bật' : 'Tắt' }}</td></tr>@endforeach</tbody></table></div></div></div></div>
    </div>

    <div class="tab-pane fade" id="tai-lieu">
        <div class="row g-3"><div class="col-lg-5"><div class="card"><div class="card-header"><h2 class="h6 mb-0">Tải tài liệu</h2></div><div class="card-body"><form method="post" action="{{ route('admin.system.documents') }}" enctype="multipart/form-data">@csrf
            <div class="mb-2"><input class="form-control" name="title" maxlength="160" placeholder="Tên tài liệu" required></div>
            <div class="mb-2"><select class="form-select" name="kind"><option value="invoice">Hóa đơn</option><option value="receipt">Phiếu thu/chi</option><option value="contract">Hợp đồng</option><option value="id_card">Giấy tờ</option><option value="other">Khác</option></select></div>
            <div class="mb-3"><input class="form-control" name="file" type="file" accept=".pdf,.png,.jpg,.jpeg,.webp" required></div>
            <div class="form-text mb-2">Lưu lõi tài liệu và cho phép nhập/nội dung trích xuất thủ công để kiểm duyệt.</div>
            <button class="btn btn-primary w-100">Tải lên</button>
        </form></div></div></div>        <div class="col-lg-7"><div class="card"><div class="card-header"><h2 class="h6 mb-0">Tài liệu gần đây</h2></div><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th class="ps-3">Tên</th><th>Loại</th><th>Trạng thái</th><th>Xem xét</th></tr></thead><tbody>@foreach($documents as $document)<tr><td class="ps-3">{{ $document->title }}</td><td>{{ $document->kind }}</td><td>{{ $document->status }}</td><td>
            <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#doc-review-{{ $document->id }}">Mở</button>
        </td></tr><tr class="collapse" id="doc-review-{{ $document->id }}"><td colspan="4" class="bg-body-tertiary px-3 py-3"><form method="post" action="{{ route('admin.system.documents.review', $document->id) }}">@csrf
            <div class="row g-2"><div class="col-md-3"><select class="form-select form-select-sm" name="status"><option value="reviewed" @selected($document->status === 'reviewed')>Đã kiểm tra</option><option value="needs_recheck" @selected($document->status === 'needs_recheck')>Cần kiểm lại</option><option value="rejected">Không nhận</option></select></div><div class="col-md-4"><textarea class="form-control form-control-sm" name="extracted_text" rows="3" placeholder="Nội dung trích xuất thủ công">{{ $document->extracted_text }}</textarea></div><div class="col-md-3"><textarea class="form-control form-control-sm" name="review_note" rows="3" placeholder="Ghi chú">{{ $document->review_note }}</textarea></div><div class="col-md-2 d-grid"><button class="btn btn-sm btn-primary">Lưu</button></div></div>
        </form></td></tr>@endforeach</tbody></table></div></div></div></div>
    </div>

    <div class="tab-pane fade" id="sao-luu">
        <div class="alert {{ $backupConfigured ? 'alert-success' : 'alert-warning' }}">{{ $backupConfigured ? 'Đã cấu hình khóa mã hóa và ổ sao lưu ngoài máy.' : 'Chưa cấu hình đầy đủ CAFE_BACKUP_KEY và CAFE_BACKUP_DISK.' }}</div>
        <div class="card"><div class="card-header"><h2 class="h6 mb-0">Bản sao lưu gần đây</h2></div><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th class="ps-3">Tệp</th><th>Kích thước</th><th>Mã hóa</th><th>Thời gian</th></tr></thead><tbody>@foreach($backups as $backup)<tr><td class="ps-3"><code>{{ $backup['name'] }}</code></td><td>{{ number_format((int) $backup['size']) }} bytes</td><td>{{ $backup['encrypted'] ? 'Có' : 'Không' }}</td><td>{{ $backup['mtime'] ? \Carbon\Carbon::createFromTimestamp($backup['mtime'])->format('d/m/Y H:i') : '—' }}</td></tr>@endforeach</tbody></table></div></div>
    </div>

    <div class="tab-pane fade" id="ai">
        <div class="row g-3"><div class="col-lg-5"><div class="card"><div class="card-header"><h2 class="h6 mb-0">Tạo tóm tắt nội bộ</h2></div><div class="card-body"><form method="post" action="{{ route('admin.system.ai') }}">@csrf
            <div class="mb-2"><select class="form-select" name="kind"><option value="daily_summary">Tóm tắt ngày</option><option value="revenue_alert">Cảnh báo doanh thu</option><option value="stock_alert">Cảnh báo kho</option></select></div>
            <div class="mb-3"><textarea class="form-control" name="input_summary" rows="6" maxlength="5000" placeholder="Dán dữ liệu đã tổng hợp: doanh thu, đơn, tồn kho..." required></textarea></div>
            <button class="btn btn-primary w-100">Tạo bằng quy tắc nội bộ</button>
            <div class="form-text mt-2">Lõi AI không gửi dữ liệu ra dịch vụ ngoài; kết quả là tóm tắt dựa trên văn bản nhập.</div>
        </form></div></div></div><div class="col-lg-7"><div class="card"><div class="card-header"><h2 class="h6 mb-0">Tóm tắt gần đây</h2></div><div class="table-responsive"><table class="table align-middle mb-0"><tbody>@foreach($insights as $insight)<tr><td class="ps-3"><strong>{{ $insight->kind }}</strong><div class="small text-muted">{{ $insight->creator_name }} · {{ \Carbon\Carbon::parse($insight->created_at)->format('d/m H:i') }}</div><div class="mt-1">{{ $insight->output }}</div></td></tr>@endforeach</tbody></table></div></div></div></div>
    </div>
</div>
@endsection
