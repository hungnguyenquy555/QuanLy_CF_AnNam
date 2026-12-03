<?php

namespace App\Http\Controllers;

use App\Support\TableBoard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TableController extends Controller
{
    /**
     * Guest request labels by type.
     *
     * @var array<string, string>
     */
    public const REQUEST_LABELS = ['call_staff' => 'Gọi nhân viên', 'request_bill' => 'Yêu cầu thanh toán'];

    /**
     * Live floor plan of every table grouped by area.
     */
    public function floor(): View
    {
        $this->role(['owner', 'cashier', 'barista']);

        return view('staff.floor', ['board' => TableBoard::build()]);
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner']);
        $table = DB::table('cafe_tables')->whereNull('deleted_at')->find($id);
        abort_unless($table, 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:40', Rule::unique('cafe_tables', 'live_name')->ignore($id)],
            'area_id' => 'nullable|integer|exists:areas,id',
            'capacity' => 'nullable|integer|min:1|max:100',
        ]);
        $values = [
            'name' => $data['name'], 'area_id' => $data['area_id'] ?? null,
            'area' => isset($data['area_id']) ? DB::table('areas')->where('id', $data['area_id'])->value('name') : null,
            'capacity' => $data['capacity'] ?? null,
        ];
        DB::table('cafe_tables')->where('id', $id)->update($values + ['live_name' => $data['name'], 'updated_at' => now()]);
        $this->audit('table.updated', 'cafe_table', $id, $this->changes($table, $values));

        return back()->with('success', 'Đã cập nhật '.$data['name'].'.');
    }

    /**
     * Move a table's open session to a free table, or merge it into a table that is already serving.
     */
    public function move(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner', 'cashier']);
        $data = $request->validate(['target_table_id' => 'required|integer|different:id']);
        $targetId = (int) $data['target_table_id'];
        abort_if($targetId === $id, 422, 'Hãy chọn một bàn khác.');
        $result = DB::transaction(function () use ($id, $targetId) {
            $tables = DB::table('cafe_tables')->whereIn('id', [$id, $targetId])->whereNull('deleted_at')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($tables->has($id) && $tables->has($targetId), 404);
            $source = $tables[$id];
            $target = $tables[$targetId];
            abort_unless($target->active, 409, 'Bàn đích đang tạm ngừng.');
            abort_unless((bool) $source->is_demo === (bool) $target->is_demo, 409, 'Không thể chuyển giữa bàn mẫu và bàn thật.');
            $sourceSession = DB::table('table_sessions')->where('cafe_table_id', $id)->whereNull('closed_at')->lockForUpdate()->first();
            abort_unless($sourceSession, 409, 'Bàn nguồn không có khách.');
            $targetSession = DB::table('table_sessions')->where('cafe_table_id', $targetId)->whereNull('closed_at')->lockForUpdate()->first();

            if (! $targetSession) {
                DB::table('table_sessions')->where('id', $sourceSession->id)->update(['cafe_table_id' => $targetId, 'updated_at' => now()]);
                DB::table('service_requests')->where('table_session_id', $sourceSession->id)->where('status', 'open')->update(['cafe_table_id' => $targetId, 'updated_at' => now()]);
                $this->audit('table.transferred', 'cafe_table', $id, ['to_table_id' => $targetId, 'session_id' => $sourceSession->id]);

                return ['action' => 'transferred', 'source' => $source, 'target' => $target];
            }

            $sourceOrder = DB::table('orders')->where('table_session_id', $sourceSession->id)->lockForUpdate()->first();
            $targetOrder = DB::table('orders')->where('table_session_id', $targetSession->id)->lockForUpdate()->first();
            abort_unless($sourceOrder->status === 'open' && $targetOrder->status === 'open', 409, 'Chỉ gộp được hai bàn đang phục vụ.');
            abort_if($sourceOrder->discount_amount > 0 || $targetOrder->discount_amount > 0, 409, 'Hãy bỏ giảm giá của hai bàn trước khi gộp, rồi giảm giá lại trên bàn đã gộp.');
            DB::table('order_batches')->where('order_id', $sourceOrder->id)->update(['order_id' => $targetOrder->id, 'updated_at' => now()]);
            DB::table('payments')->where('order_id', $sourceOrder->id)->update(['order_id' => $targetOrder->id, 'updated_at' => now()]);
            DB::table('refunds')->where('order_id', $sourceOrder->id)->update(['order_id' => $targetOrder->id, 'updated_at' => now()]);
            DB::table('orders')->where('id', $sourceOrder->id)->update(['status' => 'merged', 'updated_at' => now()]);
            DB::table('table_sessions')->where('id', $sourceSession->id)->update(['status' => 'closed', 'closed_at' => now(), 'updated_at' => now()]);
            DB::table('service_requests')->where('table_session_id', $sourceSession->id)->where('status', 'open')
                ->update(['cafe_table_id' => $targetId, 'table_session_id' => $targetSession->id, 'updated_at' => now()]);
            $this->audit('table.merged', 'cafe_table', $id, ['into_table_id' => $targetId, 'from_order_id' => $sourceOrder->id, 'into_order_id' => $targetOrder->id]);

            return ['action' => 'merged', 'source' => $source, 'target' => $target];
        }, 3);

        $message = $result['action'] === 'transferred'
            ? 'Đã chuyển khách từ '.$result['source']->name.' sang '.$result['target']->name.'.'
            : 'Đã gộp '.$result['source']->name.' vào '.$result['target']->name.'.';

        return redirect()->route('staff.table', $targetId)->with('success', $message);
    }

    /**
     * A guest at the table asks for staff or for the bill; repeated taps reuse the open request.
     */
    public function guestRequest(Request $request, string $token): RedirectResponse
    {
        $data = $request->validate(['type' => 'required|in:call_staff,request_bill']);
        $created = DB::transaction(function () use ($token, $data) {
            $table = DB::table('cafe_tables')->where('qr_token', $token)->where('active', true)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($table, 404);
            $session = DB::table('table_sessions')->where('cafe_table_id', $table->id)->whereNull('closed_at')->first();
            abort_if($data['type'] === 'request_bill' && ! $session, 409, 'Bàn chưa có món để thanh toán.');
            $open = DB::table('service_requests')->where('cafe_table_id', $table->id)->where('type', $data['type'])->where('status', 'open')->exists();
            if ($open) {
                return false;
            }
            DB::table('service_requests')->insert([
                'cafe_table_id' => $table->id, 'table_session_id' => $session?->id, 'type' => $data['type'],
                'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
            ]);

            return true;
        }, 3);
        $label = $data['type'] === 'request_bill' ? 'Đã báo quầy chuẩn bị thanh toán.' : 'Đã gọi nhân viên.';

        return back()->with('guest_notice', $created ? $label.' Nhân viên sẽ đến ngay.' : 'Yêu cầu đã được gửi trước đó, nhân viên đang đến.');
    }

    public function handleRequest(int $id): RedirectResponse
    {
        $this->role(['owner', 'cashier']);
        $updated = DB::table('service_requests')->where('id', $id)->where('status', 'open')
            ->update(['status' => 'done', 'handled_by' => Auth::id(), 'handled_at' => now(), 'updated_at' => now()]);
        abort_unless($updated === 1, 409, 'Yêu cầu đã được xử lý.');

        return back()->with('success', 'Đã đánh dấu xử lý yêu cầu của khách.');
    }
}
