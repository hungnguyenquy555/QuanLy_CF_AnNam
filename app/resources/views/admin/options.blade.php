@extends('layouts.metis')
@section('title', 'Tùy chọn món · '.$shop['shop_name'])
@section('topbar', 'Tùy chọn món')
@section('content')
<nav aria-label="breadcrumb">
    <ol class="breadcrumb mb-3">
        <li class="breadcrumb-item"><a href="{{ route('admin.dashboard') }}">Quản trị</a></li>
        <li class="breadcrumb-item active" aria-current="page">Tùy chọn món</li>
    </ol>
</nav>
<div class="mb-4">
    <h1 class="h3 mb-0">Tùy chọn đường / đá / nóng-lạnh</h1>
    <p class="text-muted mb-0">Tùy chọn miễn phí, khách chọn một mức trong mỗi nhóm. Nếu khách không chọn, hệ thống dùng lựa chọn mặc định. Pha chế thấy tùy chọn trên màn pha chế và phiếu in.</p>
</div>

<div class="row g-3 mb-4">
    @foreach($groups as $group)
    <div class="col-md-6 col-xl-4">
        <div class="card h-100">
            <div class="card-header"><h2 class="h6 mb-0">{{ $group->name }}</h2></div>
            <ul class="list-group list-group-flush">
                @foreach($values[$group->id] ?? [] as $value)
                <li class="list-group-item d-flex justify-content-between align-items-center gap-2 {{ $value->available ? '' : 'text-muted' }}">
                    <span>{{ $value->name }}
                        @if($value->is_default)<span class="badge bg-primary-subtle text-primary-emphasis ms-1">Mặc định</span>@endif
                        @unless($value->available)<span class="badge bg-secondary-subtle text-secondary-emphasis ms-1">Đang tắt</span>@endunless
                    </span>
                    <span class="d-flex gap-1">
                        @if(! $value->is_default && $value->available)
                            <form method="post" action="{{ route('admin.options.values.update', $value->id) }}">@csrf<input type="hidden" name="action" value="default"><button class="btn btn-sm btn-link p-0">Đặt mặc định</button></form>
                        @endif
                        @unless($value->is_default)
                            <form method="post" action="{{ route('admin.options.values.update', $value->id) }}">@csrf<input type="hidden" name="action" value="toggle"><button class="btn btn-sm btn-link p-0 ms-2 {{ $value->available ? 'text-danger' : '' }}">{{ $value->available ? 'Tắt' : 'Bật' }}</button></form>
                        @endunless
                    </span>
                </li>
                @endforeach
            </ul>
            <div class="card-footer">
                <form method="post" action="{{ route('admin.options.values.store', $group->id) }}" class="input-group input-group-sm">@csrf
                    <input class="form-control" name="name" maxlength="40" required placeholder="Thêm lựa chọn" aria-label="Thêm lựa chọn cho {{ $group->name }}">
                    <button class="btn btn-outline-primary">Thêm</button>
                </form>
            </div>
        </div>
    </div>
    @endforeach
    <div class="col-md-6 col-xl-4">
        <div class="card h-100 border-dashed">
            <div class="card-header"><h2 class="h6 mb-0"><i class="bi bi-plus-lg me-1"></i>Nhóm tùy chọn mới</h2></div>
            <div class="card-body">
                <form method="post" action="{{ route('admin.options.groups.store') }}">@csrf
                    <label class="form-label" for="group-name">Tên nhóm</label>
                    <input class="form-control mb-2" id="group-name" name="name" maxlength="60" required placeholder="Ví dụ: Độ ngọt sữa">
                    <label class="form-label" for="group-values">Các lựa chọn (mỗi dòng một lựa chọn, dòng đầu là mặc định)</label>
                    <textarea class="form-control mb-2" id="group-values" name="values" rows="4" required placeholder="Bình thường&#10;Nhiều sữa&#10;Ít sữa"></textarea>
                    <button class="btn btn-primary w-100">Tạo nhóm</button>
                </form>
            </div>
        </div>
    </div>
</div>

<form method="post" action="{{ route('admin.options.assign') }}" class="card">@csrf
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h2 class="h5 mb-0"><i class="bi bi-ui-checks-grid me-2"></i>Món nào có tùy chọn nào</h2>
        <button class="btn btn-primary btn-sm"><i class="bi bi-save me-1"></i> Lưu</button>
    </div>
    @if($products->isEmpty())
        <div class="card-body text-muted">Chưa có món nào.</div>
    @else
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead>
                <tr>
                    <th class="ps-3">Món</th>
                    @foreach($groups as $group)
                    <th class="text-center">
                        {{ $group->name }}<br>
                        <button type="button" class="btn btn-link btn-sm p-0" data-check-column="{{ $group->id }}">Chọn tất cả</button>
                    </th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
            @foreach($products->groupBy(fn ($product) => ($product->is_demo ? '[Mẫu] ' : '').$product->category) as $category => $items)
                <tr class="table-light"><th colspan="{{ $groups->count() + 1 }}" class="ps-3 small text-uppercase text-muted">{{ $category }}</th></tr>
                @foreach($items as $product)
                <tr>
                    <td class="ps-3 {{ $product->available ? '' : 'text-muted' }}">{{ $product->name }}@unless($product->available) <small>(ngừng bán)</small>@endunless</td>
                    @foreach($groups as $group)
                    <td class="text-center"><input class="form-check-input" type="checkbox" name="assignments[{{ $product->id }}][]" value="{{ $group->id }}" data-column="{{ $group->id }}" aria-label="{{ $group->name }} cho {{ $product->name }}" @checked(in_array($group->id, $assigned[$product->id] ?? [], true))></td>
                    @endforeach
                </tr>
                @endforeach
            @endforeach
            </tbody>
        </table>
    </div>
    @endif
</form>
<script>
document.querySelectorAll('[data-check-column]').forEach((button) => button.addEventListener('click', () => {
    const boxes = [...document.querySelectorAll('[data-column="' + button.dataset.checkColumn + '"]')];
    const check = boxes.some((box) => ! box.checked);
    boxes.forEach((box) => { box.checked = check; });
}));
</script>
@endsection
