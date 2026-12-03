<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class InventoryController extends Controller
{
    private function owner(): void
    {
        abort_unless(Auth::user()?->role === 'owner', 403);
    }

    public function index(): View
    {
        $this->owner();
        $ingredients = DB::table('ingredients')->orderBy('name')->get();
        $products = DB::table('products')->where('available', true)->orderBy('is_demo')->orderBy('category')->orderBy('name')->get();
        $recipes = DB::table('product_recipes as r')->join('ingredients as i', 'i.id', '=', 'r.ingredient_id')
            ->select('r.*', 'i.name as ingredient_name', 'i.unit')->orderBy('i.name')->get()->groupBy('product_id');
        $movements = DB::table('stock_movements as m')->join('ingredients as i', 'i.id', '=', 'm.ingredient_id')
            ->select('m.*', 'i.name as ingredient_name', 'i.unit')->orderByDesc('m.id')->limit(20)->get();

        return view('admin.inventory', compact('ingredients', 'products', 'recipes', 'movements'));
    }

    public function addIngredient(Request $request): RedirectResponse
    {
        $this->owner();
        $data = $request->validate([
            'name' => 'required|string|max:100|unique:ingredients,name',
            'unit' => 'required|string|max:20',
            'low_stock' => 'required|numeric|min:0|max:100000|decimal:0,3',
        ]);
        $id = DB::table('ingredients')->insertGetId([
            'name' => $data['name'], 'unit' => $data['unit'],
            'low_stock_milli' => (int) round((float) $data['low_stock'] * 1000),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit('ingredient.created', $id);

        return back()->with('success', 'Đã thêm nguyên liệu.');
    }

    public function adjustStock(Request $request, int $id): RedirectResponse
    {
        $this->owner();
        $data = $request->validate([
            'change' => 'required|numeric|not_in:0|min:-100000|max:100000|decimal:0,3',
            'reason' => 'required|string|max:200',
        ]);
        $changeMilli = (int) round((float) $data['change'] * 1000);
        abort_if($changeMilli === 0, 422);
        DB::transaction(function () use ($id, $changeMilli, $data) {
            $ingredient = DB::table('ingredients')->where('id', $id)->lockForUpdate()->first();
            abort_unless($ingredient, 404);
            abort_if($ingredient->stock_milli + $changeMilli < 0, 409, 'Số lượng xuất vượt tồn kho.');
            DB::table('ingredients')->where('id', $id)->update(['stock_milli' => $ingredient->stock_milli + $changeMilli, 'updated_at' => now()]);
            DB::table('stock_movements')->insert([
                'ingredient_id' => $id, 'user_id' => Auth::id(), 'change_milli' => $changeMilli,
                'reason' => $data['reason'], 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit('stock.adjusted', $id, ['change_milli' => $changeMilli]);
        }, 3);

        return back()->with('success', 'Đã cập nhật tồn kho.');
    }

    public function setRecipe(Request $request): RedirectResponse
    {
        $this->owner();
        $data = $request->validate([
            'product_id' => 'required|integer|exists:products,id',
            'ingredient_id' => 'required|integer|exists:ingredients,id',
            'quantity' => 'required|numeric|min:0|max:100000|decimal:0,3',
        ]);
        $quantityMilli = (int) round((float) $data['quantity'] * 1000);
        if ($quantityMilli === 0) {
            DB::table('product_recipes')->where('product_id', $data['product_id'])->where('ingredient_id', $data['ingredient_id'])->delete();
        } else {
            DB::table('product_recipes')->updateOrInsert(
                ['product_id' => $data['product_id'], 'ingredient_id' => $data['ingredient_id']],
                ['quantity_milli' => $quantityMilli, 'updated_at' => now(), 'created_at' => now()]
            );
        }
        $this->audit('recipe.updated', (int) $data['product_id'], ['ingredient_id' => (int) $data['ingredient_id'], 'quantity_milli' => $quantityMilli]);

        return back()->with('success', 'Đã cập nhật công thức món.');
    }

    private function audit(string $action, int $id, array $details = []): void
    {
        DB::table('audit_logs')->insert([
            'user_id' => Auth::id(), 'action' => $action, 'subject_type' => 'inventory',
            'subject_id' => $id, 'details' => json_encode($details),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
