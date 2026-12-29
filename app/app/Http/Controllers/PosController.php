<?php

namespace App\Http\Controllers;

use App\Support\ComboLines;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PosController extends Controller
{
    public function index(): RedirectResponse
    {
        $this->role(['owner', 'manager', 'cashier']);

        return redirect()->route('staff.dashboard');
    }

    public function saveDraft(Request $request): JsonResponse
    {
        $this->role(['owner', 'manager', 'cashier']);
        $data = $request->validate([
            'cart_key' => ['required', 'string', 'max:100', 'regex:/^(takeaway|delivery|table-[0-9]+)$/'],
            'request_key' => 'required|uuid',
            'lines' => 'present|array|max:30',
            'lines.*.productId' => 'required_without:lines.*.comboId|nullable|integer|exists:products,id',
            'lines.*.comboId' => 'nullable|integer|exists:combo_deals,id',
            'lines.*.choices' => 'nullable|array|max:20',
            'lines.*.choices.*' => ['string', 'regex:'.ComboLines::CHOICE_PATTERN],
            'lines.*.quantity' => 'required|integer|min:1|max:99',
            'lines.*.note' => 'nullable|string|max:300',
            'lines.*.sizeId' => 'nullable|integer',
            'lines.*.toppingIds' => 'present|array|max:20',
            'lines.*.options' => 'present|array|max:20',
        ]);
        ksort($data['lines']); // validate() lists dishes before combos; keep the order they were added in.
        $query = DB::table('pos_drafts');
        $key = ['user_id' => auth()->id(), 'cart_key' => $data['cart_key']];
        if ($data['lines'] === []) {
            $query->where($key)->delete();
        } else {
            $query->updateOrInsert($key, ['lines' => json_encode(array_values($data['lines'])), 'request_key' => $data['request_key'], 'updated_at' => now(), 'created_at' => now()]);
        }

        return response()->json(['saved' => true]);
    }
}
