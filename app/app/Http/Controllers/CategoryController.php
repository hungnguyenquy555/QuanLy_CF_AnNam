<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CategoryController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'name' => 'required|string|max:80|unique:categories,name',
            'icon' => 'nullable|string|max:16',
        ]);
        $id = DB::table('categories')->insertGetId([
            'name' => $data['name'], 'icon' => $data['icon'] ?? null,
            'sort_order' => (int) DB::table('categories')->max('sort_order') + 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit('category.created', 'category', $id, ['name' => $data['name']]);

        return back()->with('success', 'Đã thêm danh mục '.$data['name'].'.');
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner']);
        $category = DB::table('categories')->find($id);
        abort_unless($category, 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('categories', 'name')->ignore($id)],
            'icon' => 'nullable|string|max:16',
            'sort_order' => 'required|integer|min:0|max:1000',
        ]);
        DB::transaction(function () use ($id, $data): void {
            DB::table('categories')->where('id', $id)->update([
                'name' => $data['name'], 'icon' => $data['icon'] ?? null, 'sort_order' => $data['sort_order'], 'updated_at' => now(),
            ]);
            DB::table('products')->where('category_id', $id)->update(['category' => $data['name'], 'updated_at' => now()]);
        });
        $this->audit('category.updated', 'category', $id, $this->changes($category, ['name' => $data['name'], 'icon' => $data['icon'] ?? null, 'sort_order' => $data['sort_order']]));

        return back()->with('success', 'Đã cập nhật danh mục '.$data['name'].'.');
    }

    public function destroy(int $id): RedirectResponse
    {
        $this->role(['owner']);
        $category = DB::table('categories')->find($id);
        abort_unless($category, 404);
        $count = DB::table('products')->where('category_id', $id)->count();
        abort_if($count > 0, 409, 'Danh mục còn '.$count.' món. Hãy chuyển món sang danh mục khác trước khi xóa.');
        DB::table('categories')->where('id', $id)->delete();
        $this->audit('category.deleted', 'category', $id, ['name' => $category->name]);

        return back()->with('success', 'Đã xóa danh mục '.$category->name.'.');
    }
}
