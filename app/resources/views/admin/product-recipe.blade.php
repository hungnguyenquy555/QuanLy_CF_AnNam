{{-- Công thức pha chế của một món: bảng nguyên liệu × size, giá vốn từng size, topping và form thêm/sửa ngay tại chỗ. --}}
@php
    $qty = fn (?int $milli): string => $milli === null ? '—' : \App\Support\Stock::format($milli);
    $money = fn (int $value): string => number_format($value, 0, ',', '.').' ₫';
    $hasSizes = $sizes->isNotEmpty();
@endphp
<div class="card mt-4 recipe-sheet" id="cong-thuc">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div>
            <h2 class="h6 mb-0"><i class="bi bi-journal-check me-2"></i>Công thức pha chế</h2>
            <div class="small text-muted">Định lượng cho 1 ly. Mỗi ly bán ra sẽ trừ kho đúng các nguyên liệu này.</div>
        </div>
        <span class="badge text-bg-light border">{{ $recipe['rows']->count() }} nguyên liệu</span>
    </div>
    <div class="card-body">
        {{-- Giá vốn và lãi gộp từng size --}}
        <div class="row g-2 mb-4">
            @foreach($recipe['costs'] as $cost)
                @php $margin = $cost['price'] > 0 && $cost['cost'] > 0 ? (int) round(($cost['price'] - $cost['cost']) / $cost['price'] * 100) : null; @endphp
                <div class="col-sm-6 col-lg-3">
                    <div class="border rounded-3 p-3 h-100">
                        <div class="small text-muted mb-1">{{ $cost['label'] ? 'Size '.$cost['label'] : 'Mỗi ly' }} · bán {{ $money($cost['price']) }}</div>
                        <div class="fw-semibold">Giá vốn {{ $cost['cost'] > 0 ? '~'.$money($cost['cost']) : 'chưa tính được' }}</div>
                        @if($margin !== null)
                            <div class="progress mt-2" style="height:6px" role="progressbar" aria-label="Lãi gộp" aria-valuenow="{{ max(0, $margin) }}" aria-valuemin="0" aria-valuemax="100">
                                <div class="progress-bar {{ $margin >= 60 ? 'bg-success' : ($margin >= 30 ? 'bg-warning' : 'bg-danger') }}" style="width: {{ max(0, min(100, $margin)) }}%"></div>
                            </div>
                            <div class="small mt-1 {{ $margin >= 60 ? 'text-success' : ($margin >= 30 ? 'text-warning-emphasis' : 'text-danger') }}">Lãi gộp {{ $margin }}%</div>
                        @else
                            <div class="small text-muted mt-1">{{ $recipe['rows']->isEmpty() ? 'Chưa có công thức.' : 'Nguyên liệu chưa có giá nhập.' }}</div>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>

        {{-- Bảng nguyên liệu × size --}}
        @if($recipe['rows']->isEmpty())
            <div class="empty-state compact mb-4"><i class="bi bi-journal-plus"></i><strong>Món chưa có công thức</strong><span>Bán món này sẽ không trừ kho. Thêm nguyên liệu đầu tiên ở khung bên dưới.</span></div>
        @else
            <div class="table-responsive mb-2">
                <table class="table align-middle mb-0 recipe-table">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-3">Nguyên liệu</th>
                            <th class="text-end">{{ $hasSizes ? 'Mặc định' : 'Định lượng' }}</th>
                            @foreach($sizes as $size)<th class="text-end">Size {{ $size->name }}</th>@endforeach
                            <th class="text-end">Giá vốn</th>
                            @if($recipe['canEdit'])<th class="text-end pe-3"></th>@endif
                        </tr>
                    </thead>
                    <tbody>
                    @foreach($recipe['rows'] as $row)
                        <tr>
                            <td class="ps-3">
                                <span class="fw-semibold">{{ $row->name }}</span>
                                @if($row->takeaway)<span class="badge bg-info-subtle text-info-emphasis ms-1" title="Chỉ trừ khi bán mang đi">Mang đi</span>@endif
                            </td>
                            <td class="text-end text-nowrap">
                                @if($row->base !== null)
                                    <button type="button" class="btn btn-link p-0 text-body fw-semibold text-decoration-none" data-recipe-fill data-ingredient="{{ $row->ingredient_id }}" data-size="" data-quantity="{{ $row->base / 1000 }}" data-takeaway="{{ $row->takeaway ? 1 : 0 }}" title="Bấm để sửa">{{ $qty($row->base) }} {{ $row->unit }}</button>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                            @foreach($sizes as $size)
                                @php $cell = $row->sizes[$size->id]; @endphp
                                <td class="text-end text-nowrap">
                                    @if($cell['own'])
                                        <button type="button" class="btn btn-link p-0 text-body fw-semibold text-decoration-none" data-recipe-fill data-ingredient="{{ $row->ingredient_id }}" data-size="{{ $size->id }}" data-quantity="{{ $cell['milli'] / 1000 }}" data-takeaway="{{ $row->takeaway ? 1 : 0 }}" title="Bấm để sửa">{{ $qty($cell['milli']) }} {{ $row->unit }}</button>
                                        <span class="badge bg-primary-subtle text-primary-emphasis">riêng</span>
                                        @if($recipe['canEdit'])
                                            <form method="post" action="{{ route('admin.recipes.set') }}" class="d-inline">@csrf
                                                <input type="hidden" name="return_to" value="recipe"><input type="hidden" name="product_id" value="{{ $product->id }}"><input type="hidden" name="product_size_id" value="{{ $size->id }}"><input type="hidden" name="ingredient_id" value="{{ $row->ingredient_id }}"><input type="hidden" name="quantity" value="0">
                                                <button class="btn btn-sm btn-link text-muted p-0 ms-1" title="Bỏ định lượng riêng, dùng mặc định" aria-label="Bỏ định lượng riêng size {{ $size->name }} của {{ $row->name }}"><i class="bi bi-x-circle"></i></button>
                                            </form>
                                        @endif
                                    @elseif($cell['milli'] > 0)
                                        <span class="text-muted" title="Dùng định lượng mặc định">{{ $qty($cell['milli']) }} {{ $row->unit }}</span>
                                    @else
                                        <span class="text-muted">—</span>
                                    @endif
                                </td>
                            @endforeach
                            <td class="text-end text-nowrap text-muted">{{ $row->base_cost ? '~'.$money($row->base_cost) : '—' }}</td>
                            @if($recipe['canEdit'])
                                <td class="text-end pe-3 text-nowrap">
                                    <button type="button" class="btn btn-sm btn-light" data-recipe-fill data-ingredient="{{ $row->ingredient_id }}" data-size="" data-quantity="{{ ($row->base ?? 0) / 1000 }}" data-takeaway="{{ $row->takeaway ? 1 : 0 }}"><i class="bi bi-pencil"></i> Sửa</button>
                                    @if($row->base !== null)
                                        <form method="post" action="{{ route('admin.recipes.set') }}" class="d-inline">@csrf
                                            <input type="hidden" name="return_to" value="recipe"><input type="hidden" name="product_id" value="{{ $product->id }}"><input type="hidden" name="ingredient_id" value="{{ $row->ingredient_id }}"><input type="hidden" name="quantity" value="0">
                                            <button class="btn btn-sm btn-outline-danger" title="Bỏ nguyên liệu khỏi công thức" aria-label="Bỏ {{ $row->name }} khỏi công thức"><i class="bi bi-trash"></i></button>
                                        </form>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @if($hasSizes)
                <p class="small text-muted mb-4"><i class="bi bi-info-circle me-1"></i>Chữ xám là size dùng lượng <strong>mặc định</strong>. Chữ đậm có nhãn <span class="badge bg-primary-subtle text-primary-emphasis">riêng</span> là size dùng lượng khác. Bấm vào một con số để sửa.</p>
            @else
                <p class="small text-muted mb-4"><i class="bi bi-info-circle me-1"></i>Bấm vào một con số để sửa. Giá vốn tính theo giá nhập bình quân của nguyên liệu.</p>
            @endif
        @endif

        {{-- Form thêm / sửa --}}
        @if($recipe['canEdit'])
            <div class="rounded-3 p-3 bg-body-tertiary border mb-4" id="recipe-form-box">
                <h3 class="h6 mb-1"><i class="bi bi-plus-circle me-1"></i><span data-recipe-form-title>Thêm nguyên liệu</span></h3>
                <p class="small text-muted mb-3">Chọn nguyên liệu đã có trong cùng ô để sửa lượng. Nhập <strong>0</strong> để bỏ nguyên liệu.</p>
                @if($recipe['ingredients']->isEmpty())
                    <p class="small mb-0">Chưa có nguyên liệu nào. <a href="{{ route('admin.inventory') }}">Thêm nguyên liệu trong Kho</a> trước.</p>
                @else
                    <form method="post" action="{{ route('admin.recipes.set') }}" class="row g-2 align-items-end" data-recipe-form>@csrf
                        <input type="hidden" name="return_to" value="recipe">
                        <input type="hidden" name="product_id" value="{{ $product->id }}">
                        <div class="col-md-4">
                            <label class="form-label small" for="recipe-ingredient">Nguyên liệu</label>
                            <select class="form-select" id="recipe-ingredient" name="ingredient_id" required>
                                @foreach($recipe['ingredients'] as $ingredient)<option value="{{ $ingredient->id }}" data-unit="{{ $ingredient->unit }}">{{ $ingredient->name }} ({{ $ingredient->unit }})</option>@endforeach
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small" for="recipe-size">Áp dụng cho</label>
                            <select class="form-select" id="recipe-size" name="product_size_id">
                                <option value="">{{ $hasSizes ? 'Mặc định (mọi size)' : 'Mỗi ly' }}</option>
                                @foreach($sizes as $size)<option value="{{ $size->id }}">Riêng size {{ $size->name }}</option>@endforeach
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small" for="recipe-quantity">Lượng</label>
                            <div class="input-group">
                                <input class="form-control" id="recipe-quantity" name="quantity" type="number" min="0" max="100000" step="0.001" required>
                                <span class="input-group-text" data-recipe-unit>{{ $recipe['ingredients']->first()->unit }}</span>
                            </div>
                        </div>
                        <div class="col-md-3 d-grid"><button class="btn btn-primary"><i class="bi bi-check2 me-1"></i>Lưu vào công thức</button></div>
                        <div class="col-12">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="recipe-takeaway" name="takeaway" value="1">
                                <label class="form-check-label small" for="recipe-takeaway">Chỉ trừ khi bán mang đi (ly nhựa, nắp, ống hút…)</label>
                            </div>
                        </div>
                    </form>
                @endif
            </div>
        @endif

        {{-- Topping --}}
        <h3 class="h6 mb-2"><i class="bi bi-plus-square me-1"></i>Topping cộng thêm vào ly</h3>
        @if($recipe['toppings']->isEmpty())
            <p class="small text-muted mb-0">Món chưa có topping. Thêm topping ở khung Topping phía trên, rồi khai báo nguyên liệu của topping tại đây.</p>
        @else
            <div class="list-group">
                @foreach($recipe['toppings'] as $topping)
                    <div class="list-group-item">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <strong class="me-2">{{ $topping->name }}</strong>
                            @forelse($topping->lines as $line)
                                <span class="badge rounded-pill text-bg-light border fw-normal d-inline-flex align-items-center gap-1">
                                    {{ $line->name }} · {{ $qty((int) $line->quantity_milli) }} {{ $line->unit }}
                                    @if($recipe['canEdit'])
                                        <form method="post" action="{{ route('admin.topping-recipes.set') }}" class="d-inline">@csrf
                                            <input type="hidden" name="return_to" value="recipe"><input type="hidden" name="product_topping_id" value="{{ $topping->id }}"><input type="hidden" name="ingredient_id" value="{{ $line->ingredient_id }}"><input type="hidden" name="quantity" value="0">
                                            <button class="btn btn-link btn-sm p-0 text-muted lh-1" title="Bỏ nguyên liệu này" aria-label="Bỏ {{ $line->name }} khỏi topping {{ $topping->name }}"><i class="bi bi-x"></i></button>
                                        </form>
                                    @endif
                                </span>
                            @empty
                                <span class="small text-warning-emphasis"><i class="bi bi-exclamation-triangle me-1"></i>Chưa khai báo nguyên liệu: chọn topping này sẽ không trừ kho.</span>
                            @endforelse
                        </div>
                        @if($recipe['canEdit'] && $recipe['ingredients']->isNotEmpty())
                            <form method="post" action="{{ route('admin.topping-recipes.set') }}" class="row g-2 align-items-center mt-1">@csrf
                                <input type="hidden" name="return_to" value="recipe"><input type="hidden" name="product_topping_id" value="{{ $topping->id }}">
                                <div class="col-sm-5"><select class="form-select form-select-sm" name="ingredient_id" required aria-label="Nguyên liệu của topping {{ $topping->name }}">@foreach($recipe['ingredients'] as $ingredient)<option value="{{ $ingredient->id }}">{{ $ingredient->name }} ({{ $ingredient->unit }})</option>@endforeach</select></div>
                                <div class="col-sm-3"><input class="form-control form-control-sm" name="quantity" type="number" min="0" max="100000" step="0.001" required placeholder="Lượng" aria-label="Lượng"></div>
                                <div class="col-sm-4 d-grid"><button class="btn btn-sm btn-outline-primary"><i class="bi bi-plus-lg"></i> Thêm vào topping</button></div>
                            </form>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</div>
<script>
(() => {
    const form = document.querySelector('[data-recipe-form]');
    if (! form) { return; }
    const ingredient = form.querySelector('#recipe-ingredient');
    const size = form.querySelector('#recipe-size');
    const quantity = form.querySelector('#recipe-quantity');
    const takeaway = form.querySelector('#recipe-takeaway');
    const unit = form.querySelector('[data-recipe-unit]');
    const title = document.querySelector('[data-recipe-form-title]');
    const showUnit = () => { unit.textContent = ingredient.selectedOptions[0]?.dataset.unit || ''; };
    ingredient.addEventListener('change', showUnit);
    showUnit();
    document.querySelectorAll('[data-recipe-fill]').forEach((button) => button.addEventListener('click', () => {
        ingredient.value = button.dataset.ingredient;
        size.value = button.dataset.size;
        quantity.value = button.dataset.quantity;
        takeaway.checked = button.dataset.takeaway === '1';
        title.textContent = 'Sửa nguyên liệu';
        showUnit();
        document.getElementById('recipe-form-box').scrollIntoView({ behavior: 'smooth', block: 'center' });
        quantity.focus();
        quantity.select();
    }));
})();
</script>
