<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class CrmMarketingController extends Controller
{
    public function index(Request $request): View
    {
        $this->role(['owner']);
        $query = trim((string) $request->query('q', ''));
        $customers = DB::table('customers as c')
            ->leftJoin('customer_loyalty as l', 'l.customer_id', '=', 'c.id')
            ->when($query !== '', fn ($builder) => $builder->where(fn ($inner) => $inner
                ->where('c.name', 'like', '%'.$query.'%')->orWhere('c.email', 'like', '%'.$query.'%')->orWhere('c.phone', 'like', '%'.$query.'%')))
            ->orderBy('c.name')->limit(100)
            ->select('c.*', 'l.points', 'l.lifetime_points', 'l.tier')->get();
        $segments = DB::table('crm_segments')->orderBy('name')->get();
        $campaigns = DB::table('marketing_campaigns')->orderByDesc('id')->limit(30)->get();
        $vouchers = DB::table('marketing_vouchers')->orderByDesc('id')->limit(30)->get();
        $interactions = DB::table('crm_interactions as i')->join('customers as c', 'c.id', '=', 'i.customer_id')
            ->join('users as u', 'u.id', '=', 'i.created_by')->orderByDesc('i.id')->limit(30)
            ->select('i.*', 'c.name as customer_name', 'u.name as staff_name')->get();

        return view('admin.crm', compact('customers', 'segments', 'campaigns', 'vouchers', 'interactions', 'query'));
    }

    public function customer(int $id): View
    {
        $this->role(['owner']);
        $customer = DB::table('customers')->find($id);
        abort_unless($customer, 404);
        $loyalty = DB::table('customer_loyalty')->where('customer_id', $id)->first();
        $orders = DB::table('orders')->where('customer_id', $id)->orderByDesc('id')->limit(30)->get();
        $reservations = DB::table('reservations')->where('customer_id', $id)->orderByDesc('id')->limit(30)->get();
        $reviews = DB::table('reviews')->where('customer_id', $id)->orderByDesc('id')->limit(30)->get();
        $interactions = DB::table('crm_interactions as i')->join('users as u', 'u.id', '=', 'i.created_by')
            ->where('i.customer_id', $id)->orderByDesc('i.id')->select('i.*', 'u.name as staff_name')->get();
        $points = DB::table('loyalty_transactions')->where('customer_id', $id)->orderByDesc('id')->limit(50)->get();

        return view('admin.crm-customer', compact('customer', 'loyalty', 'orders', 'reservations', 'reviews', 'interactions', 'points'));
    }

    public function segment(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'kind' => 'required|in:manual,consent',
            'customer_ids' => 'nullable|array',
            'customer_ids.*' => 'integer|exists:customers,id',
        ]);
        $segmentId = DB::table('crm_segments')->insertGetId([
            'name' => $data['name'], 'kind' => $data['kind'],
            'rules' => json_encode($data['kind'] === 'consent' ? ['marketing_email' => true] : []),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($data['kind'] === 'consent') {
            $ids = DB::table('customers')->where('marketing_email', true)->pluck('id');
        } else {
            $ids = collect($data['customer_ids'] ?? []);
        }
        foreach ($ids as $customerId) {
            DB::table('crm_segment_members')->insertOrIgnore([
                'segment_id' => $segmentId, 'customer_id' => $customerId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->audit('crm.segment_created', 'crm_segment', $segmentId, ['name' => $data['name']]);

        return back()->with('success', 'Đã tạo phân nhóm khách hàng.');
    }

    public function interaction(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'kind' => 'required|in:call,message,complaint,visit,note',
            'note' => 'required|string|max:2000',
        ]);
        abort_unless(DB::table('customers')->where('id', $id)->exists(), 404);
        DB::table('crm_interactions')->insert($data + [
            'customer_id' => $id, 'created_by' => Auth::id(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit('crm.interaction_added', 'customer', $id, ['kind' => $data['kind']]);

        return back()->with('success', 'Đã ghi tương tác khách hàng.');
    }

    public function loyalty(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'action' => 'required|in:add,redeem',
            'points' => 'required|integer|min:1|max:1000000',
            'note' => 'nullable|string|max:255',
        ]);
        abort_unless(DB::table('customers')->where('id', $id)->exists(), 404);
        DB::transaction(function () use ($id, $data) {
            $loyalty = DB::table('customer_loyalty')->where('customer_id', $id)->lockForUpdate()->first();
            $current = (int) ($loyalty->points ?? 0);
            $lifetime = (int) ($loyalty->lifetime_points ?? 0);
            $points = $data['action'] === 'add' ? (int) $data['points'] : -(int) $data['points'];
            abort_if($points < 0 && abs($points) > $current, 422, 'Điểm thưởng hiện có không đủ để đổi.');
            $newLifetime = $lifetime + ($points > 0 ? $points : 0);
            $newPoints = max(0, $current + $points);
            $tier = $newLifetime >= 10000 ? 'gold' : ($newLifetime >= 3000 ? 'silver' : 'standard');
            if ($loyalty) {
                DB::table('customer_loyalty')->where('customer_id', $id)->update([
                    'points' => $newPoints, 'lifetime_points' => $newLifetime, 'tier' => $tier, 'updated_at' => now(),
                ]);
            } else {
                DB::table('customer_loyalty')->insert([
                    'customer_id' => $id, 'points' => $newPoints, 'lifetime_points' => $newLifetime,
                    'tier' => $tier, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table('loyalty_transactions')->insert([
                'customer_id' => $id, 'kind' => $data['action'], 'points' => $points,
                'note' => $data['note'] ?? null, 'created_by' => Auth::id(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 3);

        return back()->with('success', 'Đã cập nhật điểm thưởng.');
    }
}
