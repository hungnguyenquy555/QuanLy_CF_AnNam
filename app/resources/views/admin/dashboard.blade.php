@extends('layouts.cafe')
@section('title', 'Quản trị · An Nam Cafe')
@section('topbar', 'Quản trị')
@section('content')
<div class="page-head"><div><span class="eyebrow">TỔNG QUAN QUÁN</span><h1>Quản trị An Nam</h1><p class="muted">Quản lý bàn, menu và tài khoản nhân viên tại một nơi.</p></div><span class="pill">Chủ quán</span></div>
<p><a class="button secondary" href="{{ route('admin.inventory') }}">Quản lý kho & công thức món</a></p>
<div class="metrics">
    <div class="card metric-card"><div><span class="metric-label">Đơn hoàn tất hôm nay</span><span class="metric-value">{{ $todayOrders }}</span></div><span class="metric-icon">▤</span></div>
    <div class="card metric-card"><div><span class="metric-label">Tiền mặt đã thu</span><span class="metric-value">{{ number_format($todayCash,0,',','.') }} ₫</span></div><span class="metric-icon green">₫</span></div>
    <div class="card metric-card"><div><span class="metric-label">Chuyển khoản đã ghi nhận</span><span class="metric-value">{{ number_format($todayTransfer,0,',','.') }} ₫</span></div><span class="metric-icon amber">↗</span></div>
</div>
<section class="section"><div class="section-head"><h2>Bàn & mã QR</h2><span class="muted">{{ $tables->count() }} bàn</span></div>
<p class="muted">Bàn có tên “Bàn Mẫu” dùng để thử giao diện QR. Đơn từ bàn mẫu không tính vào doanh thu tổng quan.</p>
<p class="muted">Có thể xóa bàn đã phục vụ xong. Lịch sử đơn vẫn được giữ lại; bàn đang có phiên phục vụ cần kết thúc trước.</p>
<div class="card"><form method="post" action="/admin/tables" class="form-grid">@csrf <label>Tên bàn <input name="name" maxlength="40" placeholder="Bàn 01" required></label><label>Khu vực <input name="area" maxlength="80" placeholder="Sân vườn"></label><button>Thêm bàn</button></form></div>
@if($tables->isNotEmpty())<div class="card" style="margin-top:12px;overflow-x:auto"><table class="list"><thead><tr><th>Bàn</th><th>Khu vực</th><th>QR cho khách</th><th>Trạng thái</th><th></th></tr></thead><tbody>
@foreach($tables as $table)
<tr>
    <td><strong>{{ $table->name }}</strong></td>
    <td>{{ $table->area }}</td>
    <td><a target="_blank" href="{{ route('qr.menu',$table->qr_token) }}">Mở menu</a> · <a target="_blank" href="{{ route('admin.tableQr',$table->id) }}">Tải mã QR</a><br><small class="muted">Kiểm tra tên bàn trước khi in và dán</small></td>
    <td>{{ $table->active?'Đang dùng':'Tạm ngừng' }}</td>
    <td><div class="actions table-actions">
        <form method="post" action="/admin/tables/{{ $table->id }}/toggle">@csrf <button class="secondary">{{ $table->active?'Tạm ngừng':'Bật lại' }}</button></form>
        @if(in_array($table->id, $tableIdsWithOpenSession, true))
            <button type="button" class="danger" disabled title="Hãy kết thúc phiên phục vụ trước">Xóa</button>
        @else
            <form method="post" action="{{ route('admin.tables.delete', $table->id) }}" onsubmit="return confirm('Xóa bàn này khỏi danh sách? Mã QR sẽ ngừng hoạt động; lịch sử đơn vẫn được lưu.')">@csrf <button type="submit" class="danger" aria-label="Xóa {{ $table->name }}">Xóa</button></form>
        @endif
    </div></td>
</tr>
@endforeach
</tbody></table></div>@endif</section>
<section class="section"><div class="section-head"><h2>Menu</h2><span class="muted">{{ $products->count() }} món</span></div>
<p class="muted">Món mẫu chỉ xuất hiện khi quét QR của bàn mẫu; bàn thật chỉ hiển thị menu thật.</p>
<div class="card"><form method="post" action="/admin/products" class="form-grid">@csrf <label>Tên món <input name="name" maxlength="120" required></label><label>Danh mục <input name="category" maxlength="80" value="Đồ uống" required></label><label>Giá (VND) <input name="price" type="number" min="0" max="100000000" required></label><label>Mô tả <input name="description" maxlength="1000"></label><div><button>Thêm món</button></div></form></div>
@foreach($products as $product)
<div class="card admin-record">
    <form method="post" action="/admin/products/{{ $product->id }}/update" class="form-grid">@csrf <label>Tên món <input name="name" value="{{ $product->name }}" required></label><label>Danh mục <input name="category" value="{{ $product->category }}" required></label><label>Giá gốc (VND) <input name="price" type="number" min="0" value="{{ $product->price }}" required></label><label>Mô tả <input name="description" value="{{ $product->description }}"></label><label>Hiển thị <select name="available"><option value="1" @selected($product->available)>Đang bán</option><option value="0" @selected(!$product->available)>Tạm hết</option></select></label><div><button>Lưu món</button></div></form>
    <div class="size-admin"><strong>Size của món</strong><p class="muted">Khi có size, khách phải chọn một size. Giá size thay cho giá gốc.</p>
    @foreach($sizes[$product->id] ?? [] as $size)
        <form method="post" action="{{ route('admin.sizes.update', $size->id) }}" class="size-form">@csrf
            <label>Tên size <input name="name" value="{{ $size->name }}" maxlength="40" required></label>
            <label>Giá (VND) <input name="price" type="number" min="0" max="100000000" value="{{ $size->price }}" required></label>
            <label>Trạng thái <select name="available"><option value="1" @selected($size->available)>Đang bán</option><option value="0" @selected(!$size->available)>Tạm hết</option></select></label>
            <button class="secondary">Lưu size</button>
        </form>
    @endforeach
    <form method="post" action="{{ route('admin.sizes.add', $product->id) }}" class="size-form">@csrf
        <label>Size mới <input name="name" maxlength="40" placeholder="Ví dụ: M" required></label>
        <label>Giá (VND) <input name="price" type="number" min="0" max="100000000" required></label>
        <button>Thêm size</button>
    </form></div>
    <details class="size-admin"><summary><strong>Topping của món</strong></summary>
        <p class="muted">Menu chưa có giá topping; khách chỉ thấy topping sau khi bạn thêm và đặt giá.</p>
        @foreach($toppings[$product->id] ?? [] as $topping)
            <form method="post" action="{{ route('admin.toppings.update', $topping->id) }}" class="size-form">@csrf
                <label>Tên topping <input name="name" value="{{ $topping->name }}" maxlength="60" required></label>
                <label>Giá (VND) <input name="price" type="number" min="0" max="100000000" value="{{ $topping->price }}" required></label>
                <label>Trạng thái <select name="available"><option value="1" @selected($topping->available)>Đang bán</option><option value="0" @selected(!$topping->available)>Tạm hết</option></select></label>
                <button class="secondary">Lưu topping</button>
            </form>
        @endforeach
        <form method="post" action="{{ route('admin.toppings.add', $product->id) }}" class="size-form">@csrf
            <label>Topping mới <input name="name" maxlength="60" required></label>
            <label>Giá (VND) <input name="price" type="number" min="0" max="100000000" required></label>
            <button>Thêm topping</button>
        </form>
    </details>
</div>
@endforeach
</section>
<section class="section"><div class="section-head"><h2>Nhân viên</h2><span class="muted">{{ $users->count() }} tài khoản</span></div>
<div class="card"><form method="post" action="/admin/users" class="form-grid">@csrf <label>Họ tên <input name="name" required></label><label>Email <input name="email" type="email" required></label><label>Mật khẩu ban đầu <input name="password" type="password" minlength="12" required></label><label>Vai trò <select name="role"><option value="cashier">Quầy / thu ngân</option><option value="barista">Pha chế</option></select></label><div><button>Tạo tài khoản</button></div></form></div>
@if($users->isNotEmpty())<div class="card" style="margin-top:12px"><table class="list"><thead><tr><th>Tên</th><th>Email</th><th>Vai trò</th></tr></thead><tbody>@foreach($users as $user)<tr><td>{{ $user->name }}</td><td>{{ $user->email }}</td><td>{{ ['owner'=>'Chủ quán','cashier'=>'Quầy','barista'=>'Pha chế'][$user->role] ?? $user->role }}</td></tr>@endforeach</tbody></table></div>@endif
</section>
@endsection
