@extends('layouts.cafe')
@section('title', 'Kho & công thức · An Nam Cafe')
@section('topbar', 'Kho & công thức')
@section('content')
<div class="page-head"><div><span class="eyebrow">QUẢN LÝ NGUYÊN LIỆU</span><h1>Kho & công thức món</h1><p class="muted">Chỉ món đã có công thức mới trừ tồn khi quầy xác nhận. Định lượng ở đây tính cho một ly.</p></div><a class="button secondary" href="{{ route('admin.dashboard') }}">Về quản trị</a></div>
<section class="section"><div class="section-head"><h2>Nguyên liệu</h2><span class="muted">{{ $ingredients->count() }} nguyên liệu</span></div>
    <div class="card"><form method="post" action="{{ route('admin.ingredients.add') }}" class="form-grid">@csrf
        <label>Tên nguyên liệu <input name="name" maxlength="100" required placeholder="Ví dụ: Cà phê hạt"></label>
        <label>Đơn vị <input name="unit" maxlength="20" required placeholder="g, ml, quả..."></label>
        <label>Cảnh báo khi còn dưới <input name="low_stock" type="number" min="0" max="100000" step="0.001" value="0" required></label>
        <button>Thêm nguyên liệu</button>
    </form></div>
    @if($ingredients->isEmpty())<div class="empty-state">Chưa có nguyên liệu. Hãy nhập nguyên liệu và tồn đầu trước khi gắn công thức.</div>@endif
    <div class="grid" style="margin-top:14px">@foreach($ingredients as $ingredient)
        <div class="card"><div class="row"><h3 style="margin:0">{{ $ingredient->name }}</h3>@if($ingredient->stock_milli <= $ingredient->low_stock_milli)<span class="pill bad">Sắp hết</span>@endif</div>
            <p><strong>{{ number_format($ingredient->stock_milli/1000, 3, ',', '.') }} {{ $ingredient->unit }}</strong> hiện có</p>
            <form method="post" action="{{ route('admin.ingredients.adjust', $ingredient->id) }}" class="stack">@csrf
                <label>Nhập thêm (+) hoặc xuất/điều chỉnh (-) <input name="change" type="number" step="0.001" min="-100000" max="100000" required placeholder="Ví dụ: 5 hoặc -0.5"></label>
                <label>Lý do <input name="reason" maxlength="200" required placeholder="Nhập hàng, kiểm kê..."></label>
                <button class="secondary">Ghi nhận tồn kho</button>
            </form>
        </div>
    @endforeach</div>
</section>
<section class="section"><div class="section-head"><h2>Công thức cho một món</h2></div>
    <p class="muted">Nhập số lượng theo đúng đơn vị của nguyên liệu. Để 0 để bỏ nguyên liệu khỏi công thức. Chưa có công thức thì món không trừ kho.</p>
    <div class="card"><form method="post" action="{{ route('admin.recipes.set') }}" class="form-grid">@csrf
        <label>Món <select name="product_id" required>@foreach($products as $product)<option value="{{ $product->id }}">{{ $product->is_demo?'[Mẫu] ':'' }}{{ $product->name }}</option>@endforeach</select></label>
        <label>Nguyên liệu <select name="ingredient_id" required>@foreach($ingredients as $ingredient)<option value="{{ $ingredient->id }}">{{ $ingredient->name }} ({{ $ingredient->unit }})</option>@endforeach</select></label>
        <label>Lượng cho 1 ly <input name="quantity" type="number" min="0" max="100000" step="0.001" required></label>
        <button @disabled($products->isEmpty() || $ingredients->isEmpty())>Lưu công thức</button>
    </form></div>
    <div class="grid" style="margin-top:14px">@foreach($products as $product) @if(isset($recipes[$product->id]))
        <div class="card"><h3>{{ $product->name }}</h3>@if($product->is_demo)<span class="pill pending">Mẫu</span>@endif
            <ul>@foreach($recipes[$product->id] as $recipe)<li>{{ $recipe->ingredient_name }}: {{ number_format($recipe->quantity_milli/1000, 3, ',', '.') }} {{ $recipe->unit }}/ly</li>@endforeach</ul>
        </div>
    @endif @endforeach</div>
</section>
<section class="section"><div class="section-head"><h2>Biến động gần đây</h2></div>
    @if($movements->isEmpty())<div class="empty-state">Chưa có biến động kho.</div>@else
    <div class="card" style="overflow-x:auto"><table class="list"><thead><tr><th>Thời gian</th><th>Nguyên liệu</th><th>Thay đổi</th><th>Lý do</th></tr></thead><tbody>
        @foreach($movements as $movement)<tr><td>{{ \Carbon\Carbon::parse($movement->created_at)->format('d/m H:i') }}</td><td>{{ $movement->ingredient_name }}</td><td>{{ $movement->change_milli>0?'+':'' }}{{ number_format($movement->change_milli/1000,3,',','.') }} {{ $movement->unit }}</td><td>{{ $movement->reason }}</td></tr>@endforeach
    </tbody></table></div>@endif
</section>
@endsection
