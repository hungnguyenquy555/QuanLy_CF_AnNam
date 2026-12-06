<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Marketing campaigns (SRS E05).
 */
class CampaignController extends Controller
{
    public function index(): RedirectResponse
    {
        $this->role(['owner']);

        return redirect(\Illuminate\Support\Facades\Route::has('e05.index') ? route('e05.index') : route('admin.crm'));
    }

    public function campaign(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'channel' => 'required|in:email,sms,note',
            'segment_id' => 'nullable|integer|exists:crm_segments,id',
            'subject' => 'nullable|string|max:160',
            'content' => 'required|string|max:5000',
            'action' => 'required|in:draft,send',
        ]);
        $send = $data['action'] === 'send';
        $campaignId = DB::table('marketing_campaigns')->insertGetId([
            'name' => $data['name'], 'channel' => $data['channel'], 'segment_id' => $data['segment_id'] ?? null,
            'subject' => $data['subject'] ?? null, 'content' => $data['content'],
            'status' => $send ? 'sending' : 'draft', 'sent_at' => $send ? now() : null,
            'created_by' => Auth::id(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($send) {
            $customerIds = $data['segment_id']
                ? DB::table('crm_segment_members')->where('segment_id', $data['segment_id'])->pluck('customer_id')
                : DB::table('customers')->where($data['channel'] === 'sms' ? 'marketing_sms' : 'marketing_email', true)->pluck('id');
            foreach ($customerIds as $customerId) {
                DB::table('marketing_campaign_recipients')->insert([
                    'campaign_id' => $campaignId, 'customer_id' => $customerId,
                    'status' => 'sent', 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table('marketing_campaigns')->where('id', $campaignId)->update(['status' => 'sent', 'updated_at' => now()]);
        }
        $this->audit('crm.campaign_'.$data['action'], 'campaign', $campaignId, ['channel' => $data['channel']]);

        return back()->with('success', $send ? 'Đã tạo chiến dịch và lập danh sách người nhận.' : 'Đã lưu bản nháp chiến dịch.');
    }
}
