@props(['ingredients', 'lots' => [], 'lotFields' => false])
@php $lineId = 'ingredient-lines-'.\Illuminate\Support\Str::random(10); @endphp
<div id="{{ $lineId }}">
    <div data-ingredient-rows>
        <div class="row g-2 border rounded p-2 mb-2" data-ingredient-row>
            <div class="col-md-4"><label class="form-label w-100">Nguyên liệu<select name="lines[0][ingredient_id]" class="form-select" required>
                @foreach($ingredients as $ingredient)<option value="{{ $ingredient->id }}">{{ $ingredient->name }} ({{ $ingredient->unit }})</option>@endforeach
            </select></label></div>
            <div class="col-md-3"><label class="form-label w-100">Số lượng theo đơn vị gốc<input name="lines[0][quantity]" type="number" min=".001" step=".001" max="100000" class="form-control" required></label></div>
            <div class="col-md-3"><label class="form-label w-100">Tổng giá trị dòng (₫)<input name="lines[0][total_cost]" type="number" min="0" max="1000000000" value="0" class="form-control" required></label></div>
            <div class="col-md-2 d-flex align-items-end mb-2"><button class="btn btn-outline-danger" type="button" data-remove-row>Xóa dòng</button></div>
            @if($lotFields)
            <div class="col-md-4"><label class="form-label w-100">Mã lô nhập<input class="form-control" name="lines[0][lot_code]" maxlength="80"></label></div>
            <div class="col-md-3"><label class="form-label w-100">Hạn sử dụng<input class="form-control" type="date" name="lines[0][expires_on]"></label></div>
            <div class="col-md-5"><label class="form-label w-100">Lô xuất / trả / chuyển<select name="lines[0][stock_lot_id]" class="form-select"><option value="">Tự chọn theo hạn dùng</option>
                @foreach($lots as $lot)<option value="{{ $lot->id }}">{{ $lot->ingredient_name }} · {{ $lot->code }} · {{ $lot->warehouse_name }}</option>@endforeach
            </select></label></div>
            @endif
        </div>
    </div>
    <button class="btn btn-outline-secondary mb-3" type="button" data-add-row>Thêm nguyên liệu</button>
</div>
<script>
(() => {
    const root = document.getElementById(@json($lineId));
    const rows = root.querySelector('[data-ingredient-rows]');
    const template = rows.firstElementChild.cloneNode(true);
    const reindex = () => rows.querySelectorAll('[data-ingredient-row]').forEach((row, i) => {
        row.querySelectorAll('[name]').forEach(input => { input.name = input.name.replace(/lines\[\d+\]/, 'lines[' + i + ']'); });
        row.querySelector('[data-remove-row]').disabled = rows.children.length === 1;
    });
    root.querySelector('[data-add-row]').addEventListener('click', () => { rows.append(template.cloneNode(true)); reindex(); });
    rows.addEventListener('click', event => {
        const button = event.target.closest('[data-remove-row]');
        if (button && rows.children.length > 1) { button.closest('[data-ingredient-row]').remove(); reindex(); }
    });
    reindex();
})();
</script>
