<details class="card mb-4"><summary class="card-header fw-semibold">Tạo đặt bàn trực tiếp</summary>
<form class="card-body row g-3" method="post" action="{{ route('staff.reservations.store') }}">@csrf
<input type="hidden" name="staff_request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
<div class="col-md-4"><label class="form-label w-100">Tên khách<input class="form-control" name="name" maxlength="80" required></label></div>
<div class="col-md-4"><label class="form-label w-100">Điện thoại<input class="form-control" name="phone" maxlength="20" required></label></div>
<div class="col-md-4"><label class="form-label w-100">Ngày giờ đến<input class="form-control" type="datetime-local" name="reserved_at" required></label></div>
<div class="col-md-4"><label class="form-label w-100">Số khách<input class="form-control" type="number" name="guests" min="1" max="100" required></label></div>
<div class="col-md-8"><label class="form-label w-100">Yêu cầu của khách<input class="form-control" name="note" maxlength="300"></label></div>
<div class="col-12"><button class="btn btn-primary">Tạo lịch</button></div>
</form></details>
<details class="card mb-4"><summary class="card-header fw-semibold">Khách đang chờ bàn ({{ $waitingGuests->count() }})</summary><div class="card-body">
<form class="row g-2 mb-3" method="post" action="{{ route('staff.waiting.store') }}">@csrf
<div class="col-md-4"><input class="form-control" name="name" placeholder="Tên khách" aria-label="Tên khách chờ" maxlength="80" required></div>
<div class="col-md-3"><input class="form-control" name="phone" placeholder="Điện thoại" aria-label="Điện thoại khách chờ" maxlength="25"></div>
<div class="col-md-3"><input class="form-control" name="guests" type="number" placeholder="Số khách" aria-label="Số khách chờ" min="1" max="100" required></div>
<div class="col-md-2"><button class="btn btn-outline-primary">Thêm khách</button></div>
</form>
@foreach($waitingGuests as $guest)
<div class="d-flex flex-wrap align-items-center gap-2 border-top py-2">
<strong>#{{ $guest->id }} {{ $guest->name }}</strong><span>{{ $guest->guests }} khách · {{ \Carbon\Carbon::parse($guest->created_at)->format('H:i') }} · {{ $guest->status === 'called' ? 'Đã gọi khách' : 'Đang chờ' }}</span>
<form class="d-flex gap-1 ms-auto" method="post" action="{{ route('staff.waiting.update',$guest->id) }}">@csrf
<button class="btn btn-sm btn-outline-primary" name="status" value="called">Gọi khách</button>
<button class="btn btn-sm btn-outline-success" name="status" value="seated">Đã có bàn</button>
<button class="btn btn-sm btn-outline-secondary" name="status" value="cancelled">Rời hàng chờ</button>
</form></div>
@endforeach
</div></details>
