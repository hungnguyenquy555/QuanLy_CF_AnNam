<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AreaController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'name' => 'required|string|max:80|unique:areas,name',
            'description' => 'nullable|string|max:160',
        ]);
        $id = DB::table('areas')->insertGetId([
            'name' => $data['name'], 'description' => $data['description'] ?? null,
            'sort_order' => (int) DB::table('areas')->max('sort_order') + 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit('area.created', 'area', $id, ['name' => $data['name']]);

        return back()->with('success', 'Đã thêm khu vực '.$data['name'].'.');
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner']);
        $area = DB::table('areas')->find($id);
        abort_unless($area, 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('areas', 'name')->ignore($id)],
            'description' => 'nullable|string|max:160',
            'sort_order' => 'required|integer|min:0|max:1000',
        ]);
        DB::transaction(function () use ($id, $data): void {
            DB::table('areas')->where('id', $id)->update([
                'name' => $data['name'], 'description' => $data['description'] ?? null, 'sort_order' => $data['sort_order'], 'updated_at' => now(),
            ]);
            DB::table('cafe_tables')->where('area_id', $id)->update(['area' => $data['name'], 'updated_at' => now()]);
        });
        $this->audit('area.updated', 'area', $id, $this->changes($area, ['name' => $data['name'], 'description' => $data['description'] ?? null, 'sort_order' => $data['sort_order']]));

        return back()->with('success', 'Đã cập nhật khu vực '.$data['name'].'.');
    }

    public function destroy(int $id): RedirectResponse
    {
        $this->role(['owner']);
        $area = DB::table('areas')->find($id);
        abort_unless($area, 404);
        $count = DB::table('cafe_tables')->where('area_id', $id)->whereNull('deleted_at')->count();
        abort_if($count > 0, 409, 'Khu vực còn '.$count.' bàn. Hãy chuyển bàn sang khu vực khác trước khi xóa.');
        DB::table('areas')->where('id', $id)->delete();
        $this->audit('area.deleted', 'area', $id, ['name' => $area->name]);

        return back()->with('success', 'Đã xóa khu vực '.$area->name.'.');
    }
}
