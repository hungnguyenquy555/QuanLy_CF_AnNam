<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class OptionController extends Controller
{
    /**
     * Option groups with their values and the product × group assignment matrix.
     */
    public function index(): View
    {
        $this->role(['owner']);
        $groups = DB::table('option_groups')->orderBy('sort_order')->orderBy('id')->get();
        $values = DB::table('option_values')->orderBy('sort_order')->orderBy('id')->get()->groupBy('option_group_id');
        $products = DB::table('products')->orderBy('is_demo')->orderBy('category')->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'category', 'is_demo', 'available']);
        $assigned = DB::table('product_option_groups')->get()->groupBy('product_id')
            ->map(fn ($links) => $links->pluck('option_group_id')->map(fn ($id) => (int) $id)->all());

        return view('admin.options', compact('groups', 'values', 'products', 'assigned'));
    }

    public function storeGroup(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'name' => 'required|string|max:60|unique:option_groups,name',
            'values' => 'required|string|max:500',
        ]);
        $names = collect(preg_split('/[\r\n,]+/', $data['values']))->map(fn ($name) => trim($name))->filter()->unique()->values();
        abort_if($names->isEmpty(), 422, 'Nhập ít nhất một lựa chọn.');
        abort_if($names->contains(fn ($name) => mb_strlen($name) > 40), 422, 'Mỗi lựa chọn tối đa 40 ký tự.');
        $groupId = DB::transaction(function () use ($data, $names): int {
            $groupId = DB::table('option_groups')->insertGetId([
                'name' => $data['name'], 'sort_order' => (int) DB::table('option_groups')->max('sort_order') + 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($names as $index => $name) {
                DB::table('option_values')->insert([
                    'option_group_id' => $groupId, 'name' => $name, 'is_default' => $index === 0, 'sort_order' => $index,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            return $groupId;
        });
        $this->audit('option_group.created', 'option_group', $groupId, ['name' => $data['name'], 'values' => $names->all()]);

        return back()->with('success', 'Đã tạo nhóm tùy chọn '.$data['name'].'.');
    }

    public function storeValue(Request $request, int $groupId): RedirectResponse
    {
        $this->role(['owner']);
        abort_unless(DB::table('option_groups')->where('id', $groupId)->exists(), 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:40', Rule::unique('option_values', 'name')->where('option_group_id', $groupId)],
        ]);
        $id = DB::table('option_values')->insertGetId([
            'option_group_id' => $groupId, 'name' => $data['name'],
            'sort_order' => (int) DB::table('option_values')->where('option_group_id', $groupId)->max('sort_order') + 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit('option_value.created', 'option_value', $id, ['name' => $data['name']]);

        return back()->with('success', 'Đã thêm lựa chọn '.$data['name'].'.');
    }

    /**
     * Make a value the default of its group, or switch it on/off.
     */
    public function updateValue(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate(['action' => 'required|in:default,toggle']);
        $message = DB::transaction(function () use ($id, $data): string {
            $value = DB::table('option_values')->where('id', $id)->lockForUpdate()->first();
            abort_unless($value, 404);
            if ($data['action'] === 'default') {
                abort_unless($value->available, 409, 'Hãy bật lựa chọn này trước khi đặt làm mặc định.');
                DB::table('option_values')->where('option_group_id', $value->option_group_id)->update(['is_default' => false, 'updated_at' => now()]);
                DB::table('option_values')->where('id', $id)->update(['is_default' => true, 'updated_at' => now()]);
                $this->audit('option_value.default', 'option_value', $id, ['name' => $value->name]);

                return 'Đã đặt “'.$value->name.'” làm mặc định.';
            }
            $available = ! $value->available;
            abort_if(! $available && $value->is_default, 409, 'Không tắt được lựa chọn mặc định. Hãy chọn mặc định khác trước.');
            abort_if(! $available && ! DB::table('option_values')->where('option_group_id', $value->option_group_id)->where('id', '!=', $id)->where('available', true)->exists(), 409, 'Nhóm cần ít nhất một lựa chọn đang bật.');
            DB::table('option_values')->where('id', $id)->update(['available' => $available, 'updated_at' => now()]);
            $this->audit('option_value.'.($available ? 'enabled' : 'disabled'), 'option_value', $id, ['name' => $value->name]);

            return ($available ? 'Đã bật “' : 'Đã tắt “').$value->name.'”.';
        }, 3);

        return back()->with('success', $message);
    }

    /**
     * Save which option groups each product offers.
     */
    public function assign(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'assignments' => 'nullable|array',
            'assignments.*' => 'array',
            'assignments.*.*' => 'integer|exists:option_groups,id',
        ]);
        $productIds = DB::table('products')->pluck('id')->map(fn ($id) => (int) $id);
        $wanted = collect($data['assignments'] ?? [])->mapWithKeys(fn ($groupIds, $productId) => [(int) $productId => collect($groupIds)->map(fn ($id) => (int) $id)->unique()->values()->all()])
            ->only($productIds->all());
        DB::transaction(function () use ($productIds, $wanted): void {
            DB::table('product_option_groups')->whereIn('product_id', $productIds)->delete();
            foreach ($wanted as $productId => $groupIds) {
                foreach ($groupIds as $groupId) {
                    DB::table('product_option_groups')->insert(['product_id' => $productId, 'option_group_id' => $groupId]);
                }
            }
        });
        $this->audit('product_options.assigned', 'option_group', 0, ['products' => $wanted->count(), 'links' => $wanted->flatten()->count()]);

        return back()->with('success', 'Đã lưu tùy chọn cho '.$wanted->filter()->count().' món.');
    }
}
