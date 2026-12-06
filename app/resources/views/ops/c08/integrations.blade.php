@extends('layouts.metis')
@section('title', 'Đơn vị vận chuyển (C08) · '.$shop['shop_name'])
@section('topbar', 'Tích hợp ĐVVC (C08.11)')

@section('content')
<x-page-header
    title="Tích hợp đơn vị vận chuyển (C08.11)"
    subtitle="Cấu hình API đối tác giao hàng (secret được mã hóa và che kín), ánh xạ trạng thái và xử lý hàng đợi retry."
    :back="['url' => route('c08.index'), 'label' => 'Quản lý giao hàng']" />

<div class="card mb-4">
    <div class="card-header fw-semibold">Thêm / cập nhật đối tác vận chuyển</div>
    <div class="card-body">
        <form class="row g-3" method="post" action="{{ route('c08.integrations.save') }}">
            @csrf
            <div class="col-md-3">
                <label class="form-label small">Tên hiển thị</label>
                <input class="form-control form-control-sm" name="name" maxlength="120" required placeholder="VD: Ahamove Nội thành">
            </div>
            <div class="col-md-3">
                <label class="form-label small">Đối tác</label>
                <select class="form-select form-select-sm" name="provider_code" required>
                    @foreach($providerLabels as $code => $label)
                        <option value="{{ $code }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small">Chế độ</label>
                <select class="form-select form-select-sm" name="mode">
                    <option value="sandbox">Sandbox (giả lập)</option>
                    <option value="http">HTTP API</option>
                </select>
            </div>
            <div class="col-md-4">
                <label class="form-label small">Endpoint API</label>
                <input class="form-control form-control-sm" name="endpoint" type="url" placeholder="https://api.example.com/shipments">
            </div>
            <div class="col-md-5">
                <label class="form-label small">API Key / Secret (được mã hóa, không hiển thị lại)</label>
                <input class="form-control form-control-sm" name="api_key" type="password" autocomplete="new-password" placeholder="Nhập khóa mới nếu cần cập nhật">
            </div>
            <div class="col-md-2">
                <label class="form-label small">Timeout (giây)</label>
                <input class="form-control form-control-sm" name="timeout_seconds" type="number" min="1" max="60" value="10">
            </div>
            <div class="col-md-3 d-flex align-items-end">
                <label class="form-check">
                    <input class="form-check-input" type="checkbox" name="active" value="1" checked>
                    <span class="form-check-label">Kích hoạt đối tác</span>
                </label>
            </div>
            <div class="col-md-2 d-flex align-items-end">
                <button class="btn btn-sm btn-primary w-100" type="submit">Lưu cấu hình</button>
            </div>
        </form>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header fw-semibold">Danh sách đối tác vận chuyển đã cấu hình</div>
    <div class="card-body p-0">
        @if($providers->isEmpty())
            <div class="p-4 text-center text-muted">Chưa có dữ liệu đơn vị vận chuyển.</div>
        @else
            <div class="table-responsive">
                <table class="table table-sm mb-0 align-middle">
                    <thead>
                        <tr>
                            <th>Tên</th>
                            <th>Đối tác</th>
                            <th>Chế độ / Endpoint</th>
                            <th>Secret</th>
                            <th>Trạng thái</th>
                            <th>Đồng bộ cuối</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($providers as $provider)
                            <tr>
                                <td class="fw-semibold">{{ $provider->name }}</td>
                                <td>{{ $provider->provider_label }}</td>
                                <td class="small">{{ $provider->mode }} · {{ $provider->endpoint ?: 'Nội bộ / Sandbox' }}</td>
                                <td class="small"><code>{{ $provider->has_secret ? ($provider->secret_masked ?? '****') : 'Chưa đặt' }}</code></td>
                                <td>
                                    <span class="badge {{ $provider->active ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' }}">
                                        {{ $provider->active ? 'Đang bật' : 'Tắt' }}
                                    </span>
                                </td>
                                <td class="small text-muted">{{ $provider->last_status ?? 'Chưa đồng bộ' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>

<div class="card">
    <div class="card-header fw-semibold">Hàng đợi sự kiện & retry Outbox</div>
    <div class="card-body p-0">
        @if($retryQueue->isEmpty())
            <div class="p-4 text-center text-muted">Chưa có dữ liệu sự kiện vận đơn.</div>
        @else
            <div class="table-responsive">
                <table class="table table-sm mb-0 align-middle">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Loại sự kiện</th>
                            <th>Đơn giao</th>
                            <th>Trạng thái</th>
                            <th>Số lần thử</th>
                            <th>Lỗi gần nhất</th>
                            <th class="text-end">Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($retryQueue as $ev)
                            <tr>
                                <td>#{{ $ev->id }}</td>
                                <td><code>{{ $ev->event_type }}</code></td>
                                <td>#{{ $ev->aggregate_id }}</td>
                                <td><span class="badge {{ $ev->status === 'processed' ? 'bg-success-subtle text-success-emphasis' : 'bg-warning-subtle text-warning-emphasis' }}">{{ $ev->status }}</span></td>
                                <td>{{ $ev->attempts }}</td>
                                <td class="small text-danger">{{ $ev->last_error ?: '—' }}</td>
                                <td class="text-end">
                                    @if($ev->status !== 'processed')
                                        <form method="post" action="{{ route('c08.integrations.retry', $ev->id) }}">
                                            @csrf
                                            <button class="btn btn-sm btn-outline-primary" type="submit">Thử lại</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
@endsection
