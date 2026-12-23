<?php

namespace App\Http\Controllers;

use App\Support\Stock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class InventoryController extends Controller
{
    public function index(): View
    {
        $this->role(['owner']);
        $this->permission('inventory.manage');
        $ingredients = DB::table('ingredients')->orderBy('name')->get();
        $products = DB::table('products')->where('available', true)->orderBy('is_demo')->orderBy('category')->orderBy('name')->get();
        $sizes = DB::table('product_sizes')->whereIn('product_id', $products->pluck('id'))->orderBy('sort_order')->orderBy('price')->get();
        $toppings = DB::table('product_toppings')->whereIn('product_id', $products->pluck('id'))->orderBy('name')->get();
        $recipes = DB::table('product_recipes as r')->join('ingredients as i', 'i.id', '=', 'r.ingredient_id')
            ->leftJoin('product_sizes as s', 's.id', '=', 'r.product_size_id')
            ->select('r.*', 'i.name as ingredient_name', 'i.unit', 's.name as size_name')
            ->orderByRaw('r.product_size_id is not null')->orderBy('s.name')->orderBy('i.name')->get()->groupBy('product_id');
        $toppingRecipes = DB::table('topping_recipes as r')->join('ingredients as i', 'i.id', '=', 'r.ingredient_id')
            ->join('product_toppings as t', 't.id', '=', 'r.product_topping_id')
            ->select('r.*', 'i.name as ingredient_name', 'i.unit', 't.name as topping_name', 't.product_id')->orderBy('t.name')->get()->groupBy('product_id');
        $costs = [];
        foreach ($products as $product) {
            $productSizes = $sizes->where('product_id', $product->id);
            $costs[$product->id] = $productSizes->isEmpty()
                ? [['label' => null, 'price' => (int) $product->price, 'cost' => Stock::estimatedCost($product->id)]]
                : $productSizes->map(fn ($size) => ['label' => $size->name, 'price' => (int) $size->price, 'cost' => Stock::estimatedCost($product->id, $size->id)])->values()->all();
        }
        $movements = DB::table('stock_movements as m')->join('ingredients as i', 'i.id', '=', 'm.ingredient_id')
            ->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->select('m.*', 'i.name as ingredient_name', 'i.unit', 'u.name as user_name')->orderByDesc('m.id')->limit(30)->get();

        return view('admin.inventory', compact('ingredients', 'products', 'sizes', 'toppings', 'recipes', 'toppingRecipes', 'costs', 'movements'));
    }

    public function addIngredient(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'name' => 'required|string|max:100|unique:ingredients,name',
            'code' => 'nullable|string|max:30|unique:ingredients,code',
            'category' => 'nullable|string|max:60',
            'unit' => 'required|string|max:20',
            'low_stock' => 'required|numeric|min:0|max:100000|decimal:0,3',
            'purchase_unit' => 'nullable|string|max:20|required_with:purchase_factor',
            'purchase_factor' => 'nullable|numeric|gt:0|max:1000000|decimal:0,3|required_with:purchase_unit',
        ]);
        $id = DB::table('ingredients')->insertGetId([
            'name' => $data['name'], 'unit' => $data['unit'],
            'code' => $data['code'] ?? null, 'category' => $data['category'] ?? null, 'active' => true,
            'low_stock_milli' => (int) round((float) $data['low_stock'] * 1000),
            'purchase_unit' => $data['purchase_unit'] ?? null, 'purchase_factor' => $data['purchase_factor'] ?? null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit('ingredient.created', 'inventory', $id, ['name' => $data['name'], 'unit' => $data['unit']]);

        return back()->with('success', 'Đã thêm nguyên liệu.');
    }

    public function updateIngredient(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner']);
        $ingredient = DB::table('ingredients')->find($id);
        abort_unless($ingredient, 404);
        $data = $request->validate([
            'low_stock' => 'required|numeric|min:0|max:100000|decimal:0,3',
            'code' => ['nullable', 'string', 'max:30', Rule::unique('ingredients', 'code')->ignore($id)],
            'category' => 'nullable|string|max:60',
            'active' => 'nullable|boolean',
            'purchase_unit' => 'nullable|string|max:20|required_with:purchase_factor',
            'purchase_factor' => 'nullable|numeric|gt:0|max:1000000|decimal:0,3|required_with:purchase_unit',
        ]);
        $changes = [
            'low_stock_milli' => (int) round((float) $data['low_stock'] * 1000),
            'purchase_unit' => $data['purchase_unit'] ?? null,
            'purchase_factor' => isset($data['purchase_factor']) ? number_format((float) $data['purchase_factor'], 3, '.', '') : null,
            'code' => $data['code'] ?? null,
            'category' => $data['category'] ?? null,
            'active' => $request->boolean('active', true),
        ];
        DB::table('ingredients')->where('id', $id)->update($changes + ['updated_at' => now()]);
        $this->audit('ingredient.updated', 'inventory', $id, [
            'from' => ['low_stock_milli' => $ingredient->low_stock_milli, 'purchase_unit' => $ingredient->purchase_unit, 'purchase_factor' => $ingredient->purchase_factor],
            'to' => $changes,
        ]);

        return back()->with('success', 'Đã cập nhật nguyên liệu '.$ingredient->name.'.');
    }

    public function purchase(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'quantity' => 'required|numeric|gt:0|max:100000|decimal:0,3',
            'unit_choice' => 'required|in:base,purchase',
            'total_cost' => 'required|integer|min:0|max:1000000000',
            'note' => 'nullable|string|max:150',
        ]);
        $result = DB::transaction(function () use ($id, $data): array {
            $ingredient = DB::table('ingredients')->where('id', $id)->lockForUpdate()->first();
            abort_unless($ingredient, 404);
            abort_if($data['unit_choice'] === 'purchase' && ! $ingredient->purchase_factor, 422, 'Nguyên liệu này chưa khai báo đơn vị nhập hàng.');
            $factor = $data['unit_choice'] === 'purchase' ? (string) $ingredient->purchase_factor : '1';
            $quantityMilli = (int) bcmul(bcmul((string) $data['quantity'], $factor, 6), '1000', 0);
            abort_if($quantityMilli <= 0, 422, 'Số lượng nhập quá nhỏ.');
            $unitLabel = $data['unit_choice'] === 'purchase' ? $ingredient->purchase_unit : $ingredient->unit;
            $reason = 'Nhập '.rtrim(rtrim(number_format((float) $data['quantity'], 3, ',', '.'), '0'), ',').' '.$unitLabel
                .' · '.number_format($data['total_cost'], 0, ',', '.').' ₫'.(! empty($data['note']) ? ' · '.$data['note'] : '');
            $average = Stock::purchase($ingredient, $quantityMilli, (int) $data['total_cost'], $reason);
            $this->audit('stock.purchased', 'inventory', $id, [
                'quantity_milli' => $quantityMilli, 'total_cost' => (int) $data['total_cost'],
                'avg_cost' => ['from' => (string) $ingredient->avg_cost, 'to' => $average],
            ]);

            return [$ingredient, $quantityMilli, $average];
        }, 3);
        [$ingredient, $quantityMilli, $average] = $result;

        return back()->with('success', sprintf('Đã nhập %s %s %s. Giá vốn bình quân: %s ₫/%s.',
            Stock::format($quantityMilli), $ingredient->unit, $ingredient->name, number_format((float) $average, 0, ',', '.'), $ingredient->unit));
    }

    public function adjustStock(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner']);
        $type = (string) $request->input('type', 'adjustment');
        $rules = [
            'type' => 'nullable|in:adjustment,waste,stocktake',
            'reason' => [$type === 'stocktake' ? 'nullable' : 'required', 'string', 'max:200'],
        ];
        if ($type === 'adjustment') {
            $rules['change'] = 'required|numeric|not_in:0|min:-100000|max:100000|decimal:0,3';
        } else {
            $rules['quantity'] = ['required', 'numeric', $type === 'waste' ? 'gt:0' : 'min:0', 'max:100000', 'decimal:0,3'];
        }
        $data = $request->validate($rules);
        $message = DB::transaction(function () use ($id, $data, $type): string {
            $ingredient = DB::table('ingredients')->where('id', $id)->lockForUpdate()->first();
            abort_unless($ingredient, 404);
            $changeMilli = match ($type) {
                'waste' => -1 * (int) round((float) $data['quantity'] * 1000),
                'stocktake' => (int) round((float) $data['quantity'] * 1000) - (int) $ingredient->stock_milli,
                default => (int) round((float) $data['change'] * 1000),
            };
            abort_if($type !== 'stocktake' && $changeMilli === 0, 422, 'Số lượng thay đổi phải khác 0.');
            $newStock = $ingredient->stock_milli + $changeMilli;
            abort_if($newStock < 0, 409, 'Số lượng xuất vượt tồn kho.');
            abort_if($newStock < $ingredient->reserved_milli, 409, sprintf(
                'Kho phải còn ít nhất %s %s đang giữ cho món đã xác nhận. Hãy pha xong hoặc hủy món trước.',
                Stock::format((int) $ingredient->reserved_milli), $ingredient->unit,
            ));
            DB::table('ingredients')->where('id', $id)->update(['stock_milli' => $newStock, 'updated_at' => now()]);
            $reason = $data['reason'] ?? null;
            if ($type === 'stocktake') {
                $reason = 'Kiểm kê: đếm được '.Stock::format($newStock).' '.$ingredient->unit.($reason ? ' · '.$reason : '');
            }
            Stock::movement($id, $type, $changeMilli, $reason, $type === 'adjustment' && $changeMilli > 0 ? null : (string) $ingredient->avg_cost);
            $this->audit('stock.'.$type, 'inventory', $id, ['change_milli' => $changeMilli, 'from' => (int) $ingredient->stock_milli, 'to' => $newStock]);

            return match ($type) {
                'waste' => 'Đã ghi hao hụt '.Stock::format(-$changeMilli).' '.$ingredient->unit.' '.$ingredient->name.'.',
                'stocktake' => $changeMilli === 0
                    ? 'Kiểm kê khớp: '.$ingredient->name.' còn '.Stock::format($newStock).' '.$ingredient->unit.'.'
                    : 'Đã kiểm kê '.$ingredient->name.': chênh lệch '.($changeMilli > 0 ? '+' : '−').Stock::format(abs($changeMilli)).' '.$ingredient->unit.'.',
                default => 'Đã cập nhật tồn kho.',
            };
        }, 3);

        return back()->with('success', $message);
    }

    public function setRecipe(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'product_id' => 'required|integer|exists:products,id',
            'product_size_id' => ['nullable', 'integer', Rule::exists('product_sizes', 'id')->where('product_id', $request->integer('product_id'))],
            'ingredient_id' => 'required|integer|exists:ingredients,id',
            'quantity' => 'required|numeric|min:0|max:100000|decimal:0,3',
            'takeaway' => 'nullable|boolean',
            'reason' => 'nullable|string|max:255',
        ]);
        $quantityMilli = (int) round((float) $data['quantity'] * 1000);
        $sizeId = $data['product_size_id'] ?? null;
        $line = DB::table('product_recipes')->where('product_id', $data['product_id'])->where('ingredient_id', $data['ingredient_id'])
            ->when($sizeId, fn ($query) => $query->where('product_size_id', $sizeId), fn ($query) => $query->whereNull('product_size_id'));
        $previous = (clone $line)->value('quantity_milli');
        if ($quantityMilli === 0) {
            $line->delete();
        } elseif ($previous !== null) {
            $line->update(['quantity_milli' => $quantityMilli, 'takeaway' => $request->boolean('takeaway'), 'updated_at' => now()]);
        } else {
            DB::table('product_recipes')->insert([
                'product_id' => $data['product_id'], 'product_size_id' => $sizeId, 'ingredient_id' => $data['ingredient_id'],
                'quantity_milli' => $quantityMilli, 'takeaway' => $request->boolean('takeaway'), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $version = (int) (DB::table('recipe_versions')
            ->where('product_id', $data['product_id'])
            ->where(fn ($query) => $sizeId ? $query->where('product_size_id', $sizeId) : $query->whereNull('product_size_id'))
            ->max('version') ?? 0) + 1;
        $payload = DB::table('product_recipes')->where('product_id', $data['product_id'])
            ->where(fn ($query) => $sizeId ? $query->where('product_size_id', $sizeId) : $query->whereNull('product_size_id'))
            ->get(['ingredient_id', 'quantity_milli', 'takeaway'])->map(fn ($row) => (array) $row)->all();
        DB::table('recipe_versions')->insert([
            'product_id' => $data['product_id'], 'product_size_id' => $sizeId, 'version' => $version,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'reason' => $data['reason'] ?? null,
            'created_by' => Auth::id(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit('recipe.updated', 'inventory', (int) $data['product_id'], [
            'product_size_id' => $sizeId, 'ingredient_id' => (int) $data['ingredient_id'], 'from' => $previous, 'to' => $quantityMilli,
        ]);

        return $this->backToRecipe($request)->with('success', 'Đã cập nhật công thức món.');
    }

    public function setToppingRecipe(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'product_topping_id' => 'required|integer|exists:product_toppings,id',
            'ingredient_id' => 'required|integer|exists:ingredients,id',
            'quantity' => 'required|numeric|min:0|max:100000|decimal:0,3',
        ]);
        $quantityMilli = (int) round((float) $data['quantity'] * 1000);
        $keys = ['product_topping_id' => $data['product_topping_id'], 'ingredient_id' => $data['ingredient_id']];
        $previous = DB::table('topping_recipes')->where($keys)->value('quantity_milli');
        if ($quantityMilli === 0) {
            DB::table('topping_recipes')->where($keys)->delete();
        } else {
            DB::table('topping_recipes')->updateOrInsert($keys, ['quantity_milli' => $quantityMilli, 'updated_at' => now(), 'created_at' => now()]);
        }
        $this->audit('topping_recipe.updated', 'inventory', (int) $data['product_topping_id'], [
            'ingredient_id' => (int) $data['ingredient_id'], 'from' => $previous, 'to' => $quantityMilli,
        ]);

        return $this->backToRecipe($request)->with('success', 'Đã cập nhật định lượng topping.');
    }

    /**
     * Quay lại trang trước; khi lưu từ trang món thì cuộn thẳng tới khung công thức.
     */
    private function backToRecipe(Request $request): RedirectResponse
    {
        return $request->input('return_to') === 'recipe'
            ? redirect()->to(strtok(url()->previous(), '#').'#cong-thuc')
            : back();
    }
}
