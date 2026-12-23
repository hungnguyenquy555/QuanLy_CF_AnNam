{{-- The owner's messages to staff: a form and what was sent. Needs $staff and $sentMessages. --}}
<div class="row g-3">
    <div class="col-lg-5">
        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0">Gửi tin cho nhân viên</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('admin.system.notifications') }}">@csrf
                    <div class="mb-3">
                        <label class="form-label" for="message-to">Gửi cho</label>
                        <select class="form-select" id="message-to" name="user_id">
                            <option value="">Mọi người</option>
                            @foreach($staff as $person)
                                <option value="{{ $person->id }}" @selected((int) old('user_id') === $person->id)>{{ $person->name }} ({{ \App\Support\StaffRoles::label($person->role) }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="mb-3"><label class="form-label" for="message-title">Tiêu đề</label><input class="form-control" id="message-title" name="title" maxlength="160" value="{{ old('title') }}" placeholder="Ví dụ: Họp quán lúc 15:00" required></div>
                    <div class="mb-3"><label class="form-label" for="message-text">Nội dung</label><textarea class="form-control" id="message-text" name="message" maxlength="500" rows="3" required>{{ old('message') }}</textarea></div>
                    <div class="mb-3">
                        <label class="form-label" for="message-level">Mức độ</label>
                        <select class="form-select" id="message-level" name="level">
                            @foreach(['info' => 'Thông tin', 'success' => 'Tin vui', 'warning' => 'Cần chú ý', 'danger' => 'Quan trọng'] as $level => $label)
                                <option value="{{ $level }}" @selected(old('level') === $level)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="message-link">Mở trang khi bấm vào <span class="text-muted">(không bắt buộc)</span></label>
                        <input class="form-control" id="message-link" name="link" maxlength="255" value="{{ old('link') }}" placeholder="Dán địa chỉ một trang trong web này">
                    </div>
                    <button class="btn btn-primary w-100"><i class="bi bi-send me-1"></i>Gửi tin</button>
                </form>
            </div>
        </div>
    </div>
    <div class="col-lg-7">
        <div class="card">
            <div class="card-header"><h2 class="h6 mb-0">Tin đã gửi</h2></div>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <tbody>
                    @forelse($sentMessages as $sent)
                        <tr>
                            <td class="ps-3"><strong>{{ $sent->title }}</strong><div class="small">{{ $sent->message }}</div></td>
                            <td class="text-nowrap small text-muted">{{ \App\Support\VnDate::show($sent->created_at) }}</td>
                            <td class="text-nowrap pe-3 text-end">{{ $sent->opened }}/{{ $sent->readers }} người đã đọc</td>
                        </tr>
                    @empty
                        <tr><td class="ps-3 text-muted">Chưa gửi tin nào.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
