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
            <div class="col-xl-9">
                <div class="card mb-3"><div class="card-header"><h2 class="h6 mb-0">Ma trận phân quyền nhân viên</h2></div><div class="card-body">
                    <form method="post" action="{{ route('admin.system.permissions') }}">@csrf
                        <p class="text-muted small">Ô được đánh dấu là việc vai trò đó đang được làm. Chủ quán luôn có mọi quyền. Tài khoản nhân viên, phân quyền và cấu hình quán chỉ chủ quán quản lý được.</p>
                        <div class="table-responsive mb-3" style="max-height: 70vh"><table class="table table-sm align-middle mb-0">
                            <thead class="sticky-top"><tr><th class="ps-2">Quyền</th>@foreach($permissionRoles as $roleLabel)<th class="text-center small">{{ $roleLabel }}</th>@endforeach</tr></thead>
                            @foreach($permissionGroups as $group)
                            <tbody>
                                <tr class="table-light"><th class="ps-2 small" colspan="{{ count($permissionRoles) + 1 }}">{{ $group['label'] }}</th></tr>
                                @foreach($group['permissions'] as $code => $label)
                                <tr>
                                    <td class="ps-2">{{ $label }}</td>
                                    @foreach($permissionRoles as $role => $roleLabel)
                                    <td class="text-center"><input class="form-check-input" type="checkbox" name="allowed[]" value="{{ $role }}|{{ $code }}" aria-label="{{ $roleLabel }}: {{ $label }}" @checked(in_array($code, $rolePermissions[$role], true))></td>
                                    @endforeach
                                </tr>
                                @endforeach
                            </tbody>
                            @endforeach
                        </table></div>
                        <button class="btn btn-primary">Lưu phân quyền</button>
                    </form>
                </div></div>
            </div>
            <div class="col-xl-3">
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
        <p class="d-flex flex-wrap align-items-center gap-2">
            <a class="btn btn-outline-primary" href="{{ route('f03.settings') }}"><i class="bi bi-sliders me-1"></i>Chọn ai nhận thông báo gì</a>
            <a class="btn btn-outline-secondary" href="{{ route('f03.index') }}"><i class="bi bi-bell me-1"></i>Thông báo của bạn</a>
        </p>
        @include('system.f03._messages')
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
        @php
            $backupTime = fn (int $timestamp) => \Carbon\Carbon::createFromTimestamp($timestamp, config('app.timezone'));
            $latestBackup = $backups->first();
            $backedUpToday = $latestBackup !== null && $backupTime($latestBackup['mtime'])->isToday();
        @endphp
        <div class="stat-strip">
            <div class="stat">
                <span class="stat-label">Bản sao lưu mới nhất</span>
                <span class="stat-value {{ $backedUpToday ? 'text-success' : 'text-danger' }}">{{ $latestBackup ? $backupTime($latestBackup['mtime'])->format('H:i d/m') : 'Chưa có' }}</span>
                <span class="stat-note">{{ $backedUpToday ? 'Đã sao lưu hôm nay' : 'Hôm nay chưa sao lưu' }}</span>
            </div>
            <div class="stat">
                <span class="stat-label">Bản sao ngoài máy quán</span>
                <span class="stat-value {{ $backupConfigured ? 'text-success' : 'text-danger' }}">{{ $backupConfigured ? 'Đã chọn nơi cất' : 'Chưa có' }}</span>
                <span class="stat-note">{{ $backupConfigured ? 'Mỗi bản được mã hóa trước khi gửi' : 'Hỏng ổ cứng là mất cả bản sao lưu' }}</span>
            </div>
            <div class="stat">
                <span class="stat-label">Bộ hẹn giờ</span>
                <span class="stat-value {{ $schedulerIsAlive ? 'text-success' : 'text-danger' }}">{{ $schedulerIsAlive ? 'Đang chạy' : 'Không chạy' }}</span>
                <span class="stat-note">{{ $schedulerLastBeat ? 'Lần cuối '.$schedulerLastBeat->format('H:i d/m') : 'Tự sao lưu, tự ngắt ca sẽ không diễn ra' }}</span>
            </div>
        </div>
        @unless($schedulerIsAlive)
            <div class="alert alert-warning"><i class="bi bi-alarm me-2"></i>Bộ hẹn giờ không chạy nên quán sẽ không tự sao lưu và không tự ngắt ca. Nếu vừa mở web, chờ 1 phút rồi tải lại trang này. Vẫn báo như vậy thì tắt cửa sổ đang chạy web và mở lại bằng tệp <code>chay-web.ps1</code>.</div>
        @endunless
        @unless($backupConfigured)
            <div class="alert alert-warning">
                <div class="fw-semibold mb-1"><i class="bi bi-hdd-network me-2"></i>Chưa có bản sao ngoài máy quán</div>
                Cắm USB, hoặc cài Google Drive cho máy tính. Sau đó mở terminal tại thư mục <code>app</code> và chạy lệnh dưới đây, đổi đường dẫn thành thư mục bạn chọn. Từ lần đó, mỗi bản sao lưu được mã hóa và gửi sang thư mục này.
                <div class="mt-2"><code>php artisan cafe:backup-setup "E:\SaoLuuQuan"</code></div>
            </div>
        @endunless
        <div class="card">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h2 class="h6 mb-0">Bản sao lưu trên máy này</h2>
                <form method="post" action="{{ route('admin.system.backup') }}">@csrf
                    <button class="btn btn-sm btn-primary"><i class="bi bi-cloud-arrow-down me-1"></i>Sao lưu ngay</button>
                </form>
            </div>
            <div class="table-responsive"><table class="table align-middle mb-0">
                <thead><tr><th class="ps-3">Thời gian</th><th>Tệp</th><th class="text-end">Kích thước</th><th class="pe-3">Mã hóa</th></tr></thead>
                <tbody>
                @forelse($backups as $backup)
                    <tr>
                        <td class="ps-3 text-nowrap">{{ $backupTime($backup['mtime'])->format('H:i d/m/Y') }}</td>
                        <td><code>{{ $backup['name'] }}</code></td>
                        <td class="text-end text-nowrap">{{ number_format($backup['size'] / 1048576, 1, ',', '.') }} MB</td>
                        <td class="pe-3">{{ $backup['encrypted'] ? 'Có' : 'Không' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="ps-3 text-muted">Chưa có bản nào. Bấm "Sao lưu ngay" để tạo bản đầu tiên.</td></tr>
                @endforelse
                </tbody>
            </table></div>
            <div class="card-footer small text-muted">Mỗi bản gồm toàn bộ dữ liệu, ảnh món và giấy tờ đã tải lên. Hệ thống tự sao lưu lúc 02:30, máy tắt lúc đó thì sao lưu bù khi mở lại, và giữ 30 bản gần nhất. Để khôi phục, chạy <code>php artisan cafe:restore</code> tại thư mục <code>app</code>.</div>
        </div>
    </div>

    <div class="tab-pane fade" id="ai">
        <div class="alert alert-info d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <span class="small">Trợ lý cuối ngày tự tổng hợp doanh thu, ca két, bất thường và gợi ý nhập hàng (hỗ trợ cả Offline và Gemini API tùy chọn).</span>
            <a class="btn btn-sm btn-primary" href="{{ route('f10.index') }}"><i class="bi bi-stars me-1"></i>Mở Trợ lý cuối ngày (F10)</a>
        </div>
        <div class="row g-3"><div class="col-lg-5"><div class="card"><div class="card-header"><h2 class="h6 mb-0">Tạo tóm tắt nội bộ</h2></div><div class="card-body"><form method="post" action="{{ route('admin.system.ai') }}">@csrf
            <div class="mb-2"><select class="form-select" name="kind"><option value="daily_summary">Tóm tắt ngày</option><option value="revenue_alert">Cảnh báo doanh thu</option><option value="stock_alert">Cảnh báo kho</option></select></div>
            <div class="mb-3"><textarea class="form-control" name="input_summary" rows="6" maxlength="5000" placeholder="Dán dữ liệu đã tổng hợp: doanh thu, đơn, tồn kho..." required></textarea></div>
            <button class="btn btn-primary w-100">Tạo bằng quy tắc nội bộ</button>
            <div class="form-text mt-2">Lõi AI không gửi dữ liệu ra dịch vụ ngoài; kết quả là tóm tắt dựa trên văn bản nhập.</div>
        </form></div></div></div><div class="col-lg-7"><div class="card"><div class="card-header"><h2 class="h6 mb-0">Tóm tắt gần đây</h2></div><div class="table-responsive"><table class="table align-middle mb-0"><tbody>@foreach($insights as $insight)<tr><td class="ps-3"><strong>{{ $insight->kind }}</strong><div class="small text-muted">{{ $insight->creator_name }} · {{ \Carbon\Carbon::parse($insight->created_at)->format('d/m H:i') }}</div><div class="mt-1">{{ $insight->output }}</div></td></tr>@endforeach</tbody></table></div></div></div></div>
    </div>
</div>
<script>
    // Links and the backup button open a tab by its name, e.g. #tab=sao-luu. The name alone would match the tab's own
    // id, and the browser would scroll past the result message at the top of the page.
    document.addEventListener('DOMContentLoaded', () => {
        const tab = [...document.querySelectorAll('[data-bs-toggle="pill"]')].find((button) => button.dataset.bsTarget === location.hash.replace('#tab=', '#'));
        if (tab) tab.click();
    });
</script>
@endsection
