<?php

namespace App\Http\Controllers;

use App\Support\TableBoard;
use App\Support\TableGroup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TableController extends Controller
{
    public function regenerateQr(int $id): RedirectResponse
    {
        $this->role(['owner']);
        DB::transaction(function () use ($id) {
            $table = DB::table('cafe_tables')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($table, 404);
            abort_if(TableGroup::openSessionFor($id), 409, 'Hãy kết thúc phiên phục vụ trước khi cấp lại QR.');
            DB::table('cafe_tables')->where('id', $id)->update(['qr_token' => Str::random(40), 'updated_at' => now()]);
            $this->audit('table.qr_regenerated', 'cafe_table', $id);
        }, 3);

        return back()->with('success', 'Đã thu hồi QR cũ. Hãy tải và dán mã mới.');
    }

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
        $this->role(['owner', 'manager', 'cashier']);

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
        $this->role(['owner', 'manager', 'cashier']);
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
            abort_if(! $targetSession && TableGroup::isJoined($targetId), 409, $target->name.' đang ghép với bàn khác. Hãy tách bàn đó ra trước.');

            if (! $targetSession) {
                DB::table('table_sessions')->where('id', $sourceSession->id)->update(['cafe_table_id' => $targetId, 'updated_at' => now()]);
                DB::table('service_requests')->where('table_session_id', $sourceSession->id)->where('status', 'open')->update(['cafe_table_id' => $targetId, 'updated_at' => now()]);
                $this->audit('table.transferred', 'cafe_table', $id, ['to_table_id' => $targetId, 'session_id' => $sourceSession->id]);

                return ['action' => 'transferred', 'source' => $source, 'target' => $target];
            }

            $sourceOrder = DB::table('orders')->where('table_session_id', $sourceSession->id)->lockForUpdate()->first();
            $targetOrder = DB::table('orders')->where('table_session_id', $targetSession->id)->lockForUpdate()->first();
            abort_unless($sourceOrder->status === 'open' && $targetOrder->status === 'open', 409, 'Chỉ gộp được hai bàn đang phục vụ.');
            abort_if($sourceOrder->discount_amount > 0 || $targetOrder->discount_amount > 0 || (int) ($sourceOrder->member_card_discount ?? 0) > 0 || (int) ($targetOrder->member_card_discount ?? 0) > 0, 409, 'Hãy bỏ giảm giá của hai bàn trước khi gộp, rồi giảm giá lại trên bàn đã gộp.');
            DB::table('order_batches')->where('order_id', $sourceOrder->id)->update(['order_id' => $targetOrder->id, 'updated_at' => now()]);
            DB::table('payments')->where('order_id', $sourceOrder->id)->update(['order_id' => $targetOrder->id, 'updated_at' => now()]);
            DB::table('refunds')->where('order_id', $sourceOrder->id)->update(['order_id' => $targetOrder->id, 'updated_at' => now()]);
            DB::table('orders')->where('id', $sourceOrder->id)->update(['status' => 'merged', 'updated_at' => now()]);
            DB::table('table_sessions')->where('id', $sourceSession->id)->update(['status' => 'closed', 'closed_at' => now(), 'updated_at' => now()]);
            TableGroup::moveJoined($sourceSession->id, $targetSession->id);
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
     * Push free tables together with this table for one party: they share its session, so QR orders from any of them land on one bill.
     */
    public function join(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner', 'manager', 'cashier']);
        $data = $request->validate(['table_ids' => 'required|array|min:1|max:10', 'table_ids.*' => 'integer|distinct']);
        $names = DB::transaction(function () use ($id, $data) {
            $hostId = TableGroup::hostTableId($id);
            $host = DB::table('cafe_tables')->where('id', $hostId)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($host && $host->active, 409, 'Bàn chính đang tạm ngừng.');
            $session = TableGroup::openSessionFor($hostId, true);
            if (! $session) {
                $sessionId = DB::table('table_sessions')->insertGetId(['cafe_table_id' => $hostId, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
                DB::table('orders')->insert([
                    'table_session_id' => $sessionId, 'channel' => 'dine_in', 'is_demo' => (bool) $host->is_demo,
                    'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
                ]);
                $session = DB::table('table_sessions')->find($sessionId);
            }
            $tableIds = collect($data['table_ids'])->map(fn ($tableId) => (int) $tableId)->reject(fn ($tableId) => $tableId === $hostId)->values();
            abort_if($tableIds->isEmpty(), 422, 'Hãy chọn bàn khác để ghép.');
            $tables = DB::table('cafe_tables')->whereIn('id', $tableIds)->whereNull('deleted_at')->orderBy('id')->lockForUpdate()->get();
            abort_unless($tables->count() === $tableIds->count(), 404);
            foreach ($tables as $table) {
                abort_unless($table->active, 409, $table->name.' đang tạm ngừng.');
                abort_unless((bool) $table->is_demo === (bool) $host->is_demo, 409, 'Không thể ghép bàn mẫu với bàn thật.');
                abort_if(DB::table('table_sessions')->where('cafe_table_id', $table->id)->whereNull('closed_at')->exists(), 409, $table->name.' đang có khách. Dùng "Gộp bàn" để gộp hóa đơn hai bàn.');
                abort_if((int) $table->joined_session_id !== (int) $session->id && TableGroup::isJoined($table->id), 409, $table->name.' đang ghép với bàn khác.');
            }
            DB::table('cafe_tables')->whereIn('id', $tableIds)->update(['joined_session_id' => $session->id, 'updated_at' => now()]);
            $this->audit('table.joined', 'cafe_table', $hostId, ['session_id' => $session->id, 'table_ids' => $tableIds->all()]);

            return ['host' => $host->name, 'tables' => $tables->pluck('name')->implode(', ')];
        }, 3);

        return redirect()->route('staff.table', TableGroup::hostTableId($id))->with('success', 'Đã ghép '.$names['tables'].' vào '.$names['host'].'. Khách quét QR ở bàn nào cũng gọi chung một hóa đơn.');
    }

    /**
     * Take a joined table back out of the party; it becomes a free table again.
     */
    public function unjoin(int $id): RedirectResponse
    {
        $this->role(['owner', 'manager', 'cashier']);
        $result = DB::transaction(function () use ($id) {
            $table = DB::table('cafe_tables')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($table && $table->joined_session_id, 409, 'Bàn này không ghép với bàn nào.');
            $hostId = (int) DB::table('table_sessions')->where('id', $table->joined_session_id)->value('cafe_table_id');
            DB::table('cafe_tables')->where('id', $id)->update(['joined_session_id' => null, 'updated_at' => now()]);
            $this->audit('table.unjoined', 'cafe_table', $id, ['session_id' => $table->joined_session_id]);

            return ['name' => $table->name, 'host_id' => $hostId];
        }, 3);

        return redirect()->route('staff.table', $result['host_id'])->with('success', 'Đã tách '.$result['name'].' ra, bàn trở lại trống.');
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
            $session = TableGroup::openSessionFor($table->id);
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
        $this->role(['owner', 'manager', 'cashier', 'waiter']);
        $updated = DB::table('service_requests')->where('id', $id)->where('status', 'open')
            ->update(['status' => 'done', 'handled_by' => Auth::id(), 'handled_at' => now(), 'updated_at' => now()]);
        abort_unless($updated === 1, 409, 'Yêu cầu đã được xử lý.');

        return back()->with('success', 'Đã đánh dấu xử lý yêu cầu của khách.');
    }
}
