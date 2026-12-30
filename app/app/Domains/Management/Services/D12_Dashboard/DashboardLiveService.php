<?php

namespace App\Domains\Management\Services\D12_Dashboard;

use App\Domains\Operations\Services\C04_Inventory\StockQueryService;
use App\Domains\Pos\Services\B02_TableArea\TableManagementService;
use App\Domains\Pos\Services\B06_CashShift\CashShiftService;
use App\Models\User;
use App\Support\OrderLedger;
use App\Support\StaffMenu;
use App\Support\Stock;
use App\Support\VnDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * D12 — Tình trạng hiện tại và cảnh báo (D12.22..D12.26). CHỈ ĐỌC: chỉ gọi hàm đọc của B02, B06, C04 và OrderLedger.
 */
final class DashboardLiveService
{
    /** Ngưỡng cảnh báo hủy món: tối thiểu số món và tỷ lệ (basis point) trên tổng món đã xác nhận trong kỳ. */
    public const CANCEL_MIN_ITEMS = 3;

    public const CANCEL_RATE_BP = 1000;

    /** Ngưỡng cảnh báo hoàn tiền: số phiếu hoặc tỷ lệ tiền hoàn trên doanh thu thuần (basis point). */
    public const REFUND_MIN_COUNT = 3;

    public const REFUND_RATE_BP = 500;

    public const ORDER_LIST_LIMIT = 15;

    public function __construct(
        private readonly TableManagementService $tables,
        private readonly CashShiftService $shifts,
        private readonly StockQueryService $stock,
    ) {}

    /**
     * D12.22: đếm bàn trống / đang dùng / chờ trả / khóa theo sơ đồ bàn B02 (bỏ bàn demo).
     *
     * @return array{total: int, counts: array<string, int>, labels: array<string, string>}
     */
    public function tables(?int $branchId): array
    {
        $board = $this->tables->buildBoard($branchId ?? 0);
        $counts = array_fill_keys(array_keys(TableManagementService::STATUS_META), 0);
        $total = 0;
        foreach ($board['tables'] as $table) {
            if (! empty($table->is_demo)) {
                continue;
            }
            $counts[$table->board_status]++;
            $total++;
        }

        return [
            'total' => $total,
            'counts' => $counts,
            'labels' => array_map(fn (array $meta): string => $meta['label'], TableManagementService::STATUS_META),
        ];
    }

    /**
     * D12.23: đơn đang mở theo trạng thái nghiệp vụ (OrderLedger::workflow) kèm liên kết chi tiết; món đang chờ pha.
     *
     * @param  array<string, mixed>  $filters
     * @return array{total: int, by_status: array<string, int>, recent: list<array<string, mixed>>, kitchen: array{pending: int, preparing: int, ready: int}}
     */
    public function orders(array $filters): array
    {
        $open = DashboardScope::applyOrderScope(DB::table('orders as o'), $filters)
            ->where('o.status', 'open')
            ->orderByDesc('o.created_at')
            ->orderByDesc('o.id')
            ->limit(300)
            ->get(['o.*']);

        $byStatus = [];
        $recent = [];
        $viewer = Auth::user();
        $orderRoute = $viewer instanceof User ? StaffMenu::orderRoute($viewer) : null;
        foreach ($open as $order) {
            $status = OrderLedger::workflow($order);
            $byStatus[$status] = ($byStatus[$status] ?? 0) + 1;
            if (count($recent) < self::ORDER_LIST_LIMIT) {
                $recent[] = [
                    'id' => (int) $order->id,
                    'code' => (string) ($order->order_code ?? '#'.$order->id),
                    'label' => OrderLedger::label($order),
                    'channel' => DashboardScope::CHANNELS[$order->channel] ?? (string) $order->channel,
                    'status' => $status,
                    'created_at' => (string) $order->created_at,
                    'url' => $orderRoute !== null ? route($orderRoute, $order->id) : null,
                ];
            }
        }
        arsort($byStatus);

        $kitchen = DashboardScope::applyOrderScope(
            DB::table('order_items as i')
                ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
                ->join('orders as o', 'o.id', '=', 'b.order_id'),
            $filters
        )
            ->where('o.status', 'open')
            ->where('b.status', 'confirmed')
            ->whereIn('i.status', ['pending', 'preparing', 'ready'])
            ->selectRaw('i.status, SUM(i.quantity) as qty')
            ->groupBy('i.status')
            ->pluck('qty', 'status');

        return [
            'total' => $open->count(),
            'by_status' => $byStatus,
            'recent' => $recent,
            'kitchen' => [
                'pending' => (int) ($kitchen['pending'] ?? 0),
                'preparing' => (int) ($kitchen['preparing'] ?? 0),
                'ready' => (int) ($kitchen['ready'] ?? 0),
            ],
        ];
    }

    /**
     * D12.24: nhân viên đang làm việc, ghi rõ nguồn (chấm công D06 đang mở, ca bán B06 đang mở).
     *
     * @return array{count: int, people: list<array{user_id: int, name: string, sources: list<string>, since: string}>}
     */
    public function staff(?int $branchId): array
    {
        $people = [];
        $attendance = DB::table('attendance_records as a')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->whereNotNull('a.check_in_at')
            ->whereNull('a.check_out_at')
            ->where('a.status', '!=', 'absent')
            ->when($branchId !== null, fn ($q) => $q->where(fn ($sub) => $sub->where('u.branch_id', $branchId)->orWhereNull('u.branch_id')))
            ->orderBy('a.check_in_at')
            ->get(['u.id', 'u.name', 'a.check_in_at']);
        foreach ($attendance as $row) {
            $people[(int) $row->id] = ['user_id' => (int) $row->id, 'name' => (string) $row->name, 'sources' => ['Chấm công'], 'since' => (string) $row->check_in_at];
        }

        $shifts = DB::table('cash_shifts as c')
            ->join('users as u', 'u.id', '=', 'c.opened_by')
            ->where('c.status', 'open')
            ->when($branchId !== null, fn ($q) => $q->where(fn ($sub) => $sub->where('c.branch_id', $branchId)->orWhereNull('c.branch_id')))
            ->orderBy('c.opened_at')
            ->get(['u.id', 'u.name', 'c.opened_at', 'c.register_name']);
        foreach ($shifts as $row) {
            $label = 'Ca bán ('.$row->register_name.')';
            if (isset($people[(int) $row->id])) {
                $people[(int) $row->id]['sources'][] = $label;

                continue;
            }
            $people[(int) $row->id] = ['user_id' => (int) $row->id, 'name' => (string) $row->name, 'sources' => [$label], 'since' => (string) $row->opened_at];
        }

        return ['count' => count($people), 'people' => array_values($people)];
    }

    /**
     * D12.25: nguyên liệu dưới ngưỡng, lô sắp hết hạn và đã hết hạn (C04). Giá trị tồn chỉ trả cho người xem giá vốn.
     *
     * @return array{low: list<array<string, mixed>>, expiring: list<array<string, mixed>>, expired: list<array<string, mixed>>, expiry_days: int}
     */
    public function stockAlerts(bool $withValue): array
    {
        $alerts = $this->stock->alerts();
        $lot = function (object $lot) use ($withValue): array {
            $row = [
                'ingredient' => (string) $lot->ingredient_name,
                'warehouse' => (string) $lot->warehouse_name,
                'lot_code' => (string) ($lot->code ?? ''),
                'expires_on' => (string) $lot->expires_on,
                'quantity' => Stock::format((int) $lot->quantity_milli).' '.$lot->unit,
            ];
            if ($withValue) {
                $row['value'] = (int) $lot->value;
            }

            return $row;
        };

        return [
            'low' => $alerts['low']->map(fn (array $row): array => [
                'ingredient' => (string) $row['name'],
                'scope' => (string) $row['scope'],
                'quantity' => Stock::format((int) $row['quantity_milli']).' '.$row['unit'],
                'threshold' => Stock::format((int) $row['threshold_milli']).' '.$row['unit'],
            ])->values()->all(),
            'expiring' => $alerts['expiring']->map($lot)->values()->all(),
            'expired' => $alerts['expired']->map($lot)->values()->all(),
            'expiry_days' => (int) $alerts['expiry_days'],
        ];
    }

    /**
     * D12.26: cảnh báo bất thường theo quy tắc định lượng: ca lệch két, ca mở quá giờ, hủy món nhiều, hoàn tiền nhiều.
     *
     * @param  array<string, mixed>  $filters
     * @return list<array{type: string, level: string, title: string, detail: string, url: string|null}>
     */
    public function anomalies(CarbonImmutable $from, CarbonImmutable $to, array $filters, int $netRevenue, int $refundCount, int $refundAmount, int $validItems): array
    {
        $alerts = [];
        $hasShiftRoute = Route::has('b06.show');

        $branchId = $filters['branch_id'] ?? null;
        $mismatched = DB::table('cash_shifts as c')
            ->leftJoin('users as u', 'u.id', '=', 'c.closed_by')
            ->where('c.status', 'closed')
            ->whereBetween('c.closed_at', [$from, $to])
            ->whereNotNull('c.difference')
            ->where('c.difference', '!=', 0)
            ->when($branchId !== null, fn ($q) => $q->where(fn ($sub) => $sub->where('c.branch_id', $branchId)->orWhereNull('c.branch_id')))
            ->orderByDesc('c.closed_at')
            ->get(['c.id', 'c.register_name', 'c.difference', 'c.closed_at', 'c.close_note', 'u.name as closed_by_name']);
        foreach ($mismatched as $shift) {
            $difference = (int) $shift->difference;
            $alerts[] = [
                'type' => 'cash_mismatch',
                'level' => 'danger',
                'title' => 'Ca #'.$shift->id.' lệch két '.($difference > 0 ? 'thừa ' : 'thiếu ').number_format(abs($difference), 0, ',', '.').' ₫',
                'detail' => trim(($shift->register_name ?? '').' · chốt lúc '.VnDate::show($shift->closed_at).' bởi '.($shift->closed_by_name ?? '—').($shift->close_note ? ' · Lý do: '.$shift->close_note : '')),
                'url' => $hasShiftRoute ? route('b06.show', $shift->id) : null,
            ];
        }

        foreach ($this->shifts->overdueShifts() as $shift) {
            $alerts[] = [
                'type' => 'shift_overdue',
                'level' => 'warning',
                'title' => 'Ca #'.$shift->id.' đã mở '.$shift->open_hours.' giờ chưa chốt',
                'detail' => 'Mở bởi '.($shift->opened_by_name ?? '—').' lúc '.VnDate::show($shift->opened_at),
                'url' => $hasShiftRoute ? route('b06.show', $shift->id) : null,
            ];
        }

        $cancelled = (int) DashboardScope::applyOrderScope(
            DB::table('order_items as i')
                ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
                ->join('orders as o', 'o.id', '=', 'b.order_id'),
            $filters
        )
            ->where('i.status', 'cancelled')
            ->whereBetween('i.cancelled_at', [$from, $to])
            ->sum('i.quantity');
        $cancelRate = DashboardScope::basisPoints($cancelled, $cancelled + $validItems);
        if ($cancelled >= self::CANCEL_MIN_ITEMS && $cancelRate !== null && $cancelRate >= self::CANCEL_RATE_BP) {
            $alerts[] = [
                'type' => 'cancellations',
                'level' => 'warning',
                'title' => 'Hủy món nhiều: '.$cancelled.' món ('.DashboardScope::formatBp($cancelRate).')',
                'detail' => 'Ngưỡng: từ '.self::CANCEL_MIN_ITEMS.' món và '.DashboardScope::formatBp(self::CANCEL_RATE_BP).' số món trong kỳ.',
                'url' => null,
            ];
        }

        $refundRate = DashboardScope::basisPoints($refundAmount, $netRevenue);
        if ($refundCount >= self::REFUND_MIN_COUNT || ($refundCount > 0 && ($refundRate === null || $refundRate >= self::REFUND_RATE_BP))) {
            $alerts[] = [
                'type' => 'refunds',
                'level' => 'warning',
                'title' => 'Hoàn tiền nhiều: '.$refundCount.' phiếu, '.number_format($refundAmount, 0, ',', '.').' ₫',
                'detail' => 'Ngưỡng: từ '.self::REFUND_MIN_COUNT.' phiếu hoặc từ '.DashboardScope::formatBp(self::REFUND_RATE_BP).' doanh thu thuần'
                    .($refundRate !== null ? ' (hiện '.DashboardScope::formatBp($refundRate).')' : '').'.',
                'url' => null,
            ];
        }

        return $alerts;
    }
}
