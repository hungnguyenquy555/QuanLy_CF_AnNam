<?php

namespace App\Domains\Operations\Services\C04_Inventory;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\DocumentSequenceService;
use App\Domains\Shared\InventoryService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * C04.08, C04.10..C04.14 — stock adjustments and stocktakes.
 * Flow: counting -> submitted (proposal with quantity & value delta) -> posted once by a manager (or rejected).
 * The delta is fixed at the count snapshot, so movements after the snapshot are kept (compensation approach, C04.12).
 */
final class StocktakeService
{
    /**
     * @var array<string, string>
     */
    public const KINDS = [
        'periodic' => 'Kiểm kê định kỳ',
        'adhoc' => 'Kiểm kê đột xuất',
        'adjustment' => 'Điều chỉnh tồn kho',
    ];

    /**
     * @var array<string, string>
     */
    public const STATUSES = [
        'counting' => 'Đang kiểm đếm',
        'submitted' => 'Chờ duyệt',
        'posted' => 'Đã duyệt & ghi sổ',
        'rejected' => 'Từ chối',
    ];

    public function __construct(
        private readonly StockLedgerService $ledger,
        private readonly StockQueryService $query,
    ) {}

    /**
     * @return Collection<int, object>
     */
    public function list(): Collection
    {
        return DB::table('stocktakes as s')
            ->join('warehouses as w', 'w.id', '=', 's.warehouse_id')
            ->leftJoin('users as c', 'c.id', '=', 's.created_by')
            ->leftJoin('users as a', 'a.id', '=', 's.approved_by')
            ->select('s.*', 'w.name as warehouse_name', 'c.name as creator_name', 'a.name as approver_name')
            ->selectRaw('(select count(*) from stocktake_lines l where l.stocktake_id = s.id and l.delta_milli != 0) as diff_lines')
            ->orderByDesc('s.id')
            ->limit(200)
            ->get();
    }

    /**
     * C04.12: snapshot vs counted vs current quantity, with the movements that happened after the snapshot.
     *
     * @return array{stocktake: object, lines: Collection<int, object>}
     */
    public function find(int $id): array
    {
        $stocktake = DB::table('stocktakes as s')
            ->join('warehouses as w', 'w.id', '=', 's.warehouse_id')
            ->leftJoin('users as c', 'c.id', '=', 's.created_by')
            ->leftJoin('users as a', 'a.id', '=', 's.approved_by')
            ->where('s.id', $id)
            ->select('s.*', 'w.name as warehouse_name', 'c.name as creator_name', 'a.name as approver_name')
            ->first();
        abort_unless($stocktake, 404, 'Không tìm thấy phiên kiểm kê.');
        $quantities = $this->query->warehouseQuantities();

        $lines = DB::table('stocktake_lines as l')
            ->join('ingredients as i', 'i.id', '=', 'l.ingredient_id')
            ->where('l.stocktake_id', $id)
            ->select('l.*', 'i.name as ingredient_name', 'i.code as ingredient_code', 'i.unit', 'i.avg_cost')
            ->orderBy('i.name')
            ->get()
            ->map(function (object $line) use ($quantities, $stocktake): object {
                $line->current_milli = $quantities[(int) $line->ingredient_id][(int) $stocktake->warehouse_id]['total'] ?? 0;
                $line->moved_since_milli = $line->current_milli - (int) $line->system_milli;
                $line->expected_after_post_milli = $line->current_milli + (int) $line->delta_milli;

                return $line;
            });

        return ['stocktake' => $stocktake, 'lines' => $lines];
    }

    /**
     * C04.10 / C04.11: open a counting session for a warehouse, optionally scoped to one ingredient category.
     *
     * @param  array{kind: string, warehouse_id: int|string, reason?: string|null, category?: string|null, request_key: string}  $data
     * @return array{stocktake_id: int, replayed: bool}
     */
    public function open(array $data, int $actorId): array
    {
        abort_unless(in_array($data['kind'], ['periodic', 'adhoc'], true), 422, 'Loại kiểm kê không hợp lệ.');
        abort_if($data['kind'] === 'adhoc' && trim((string) ($data['reason'] ?? '')) === '', 422, 'Kiểm kê đột xuất cần ghi lý do.');

        return DB::transaction(function () use ($data, $actorId): array {
            if ($existing = $this->existing($data['request_key'], $actorId)) {
                return ['stocktake_id' => $existing, 'replayed' => true];
            }

            return ['stocktake_id' => $this->openSession($data, $actorId), 'replayed' => false];
        }, 3);
    }

    /**
     * Create a counting session with one line per in-scope ingredient. Call inside a transaction.
     * Periodic sessions opened by a schedule carry scheduled_for and stocktake_schedule_id (C04.10).
     *
     * @param  array{kind: string, warehouse_id: int|string, reason?: string|null, category?: string|null, request_key: string, scheduled_for?: string|null, stocktake_schedule_id?: int|null}  $data
     */
    public function openSession(array $data, int $actorId): int
    {
        $warehouse = $this->ledger->activeWarehouse((int) $data['warehouse_id']);
        $category = trim((string) ($data['category'] ?? ''));
        $quantities = $this->query->warehouseQuantities();
        $ingredients = DB::table('ingredients')->where('active', true)
            ->when($category !== '', fn ($query) => $query->where('category', $category))
            ->orderBy('name')->get();
        abort_if($ingredients->isEmpty(), 422, 'Không có nguyên liệu nào trong phạm vi kiểm kê.');

        $reason = trim((string) ($data['reason'] ?? ''));
        $scope = 'Phạm vi: '.($category !== '' ? 'nhóm '.$category : 'toàn bộ nguyên liệu');
        $id = $this->insertHeader($data['kind'], (int) $warehouse->id, $reason !== '' ? $scope.' · '.$reason : $scope, $data['request_key'], $actorId, 'counting');
        DB::table('stocktakes')->where('id', $id)->update([
            'scope' => json_encode(['category' => $category !== '' ? $category : null, 'ingredient_ids' => $ingredients->pluck('id')->map(fn ($id): int => (int) $id)->all()]),
            'scheduled_for' => $data['scheduled_for'] ?? null,
            'stocktake_schedule_id' => $data['stocktake_schedule_id'] ?? null,
        ]);
        foreach ($ingredients as $ingredient) {
            $system = $quantities[(int) $ingredient->id][(int) $warehouse->id]['total'] ?? 0;
            DB::table('stocktake_lines')->insert([
                'stocktake_id' => $id,
                'ingredient_id' => $ingredient->id,
                'system_milli' => $system,
                'counted_milli' => $system,
                'delta_milli' => 0,
                'value_delta' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        AuditService::record('stocktake.opened', 'stocktake', $id, [
            'kind' => $data['kind'], 'warehouse_id' => (int) $warehouse->id, 'lines' => $ingredients->count(),
            'scheduled_for' => $data['scheduled_for'] ?? null,
        ], reason: $reason ?: null, actorId: $actorId);

        return $id;
    }

    /**
     * C04.08: propose a stock adjustment (difference movement with reason), waiting for approval.
     *
     * @param  array{warehouse_id: int|string, reason: string, request_key: string, lines: list<array{ingredient_id: int|string, change: string, note?: string|null}>}  $data
     * @return array{stocktake_id: int, replayed: bool}
     */
    public function proposeAdjustment(array $data, int $actorId): array
    {
        return DB::transaction(function () use ($data, $actorId): array {
            if ($existing = $this->existing($data['request_key'], $actorId)) {
                return ['stocktake_id' => $existing, 'replayed' => true];
            }
            $warehouse = $this->ledger->activeWarehouse((int) $data['warehouse_id']);
            $quantities = $this->query->warehouseQuantities();
            $id = $this->insertHeader('adjustment', (int) $warehouse->id, trim($data['reason']), $data['request_key'], $actorId, 'submitted');
            $seen = [];
            foreach ($data['lines'] as $line) {
                $ingredient = DB::table('ingredients')->find((int) $line['ingredient_id']);
                abort_unless($ingredient, 422, 'Không tìm thấy nguyên liệu.');
                abort_if(isset($seen[$ingredient->id]), 422, 'Mỗi nguyên liệu chỉ xuất hiện một lần trong phiếu điều chỉnh.');
                $seen[$ingredient->id] = true;
                $delta = InventoryService::decimalToMilli((string) $line['change']);
                abort_if($delta === 0, 422, 'Số lượng điều chỉnh phải khác 0.');
                $system = $quantities[(int) $ingredient->id][(int) $warehouse->id]['total'] ?? 0;
                abort_if($system + $delta < 0, 422, 'Điều chỉnh làm tồn '.$ingredient->name.' trong kho bị âm.');
                DB::table('stocktake_lines')->insert([
                    'stocktake_id' => $id,
                    'ingredient_id' => $ingredient->id,
                    'system_milli' => $system,
                    'counted_milli' => $system + $delta,
                    'delta_milli' => $delta,
                    'value_delta' => $this->signedValue($delta, (string) $ingredient->avg_cost),
                    'note' => isset($line['note']) ? mb_substr((string) $line['note'], 0, 255) : null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            AuditService::record('stock.adjustment_proposed', 'stocktake', $id, ['warehouse_id' => (int) $warehouse->id, 'lines' => count($seen)], reason: $data['reason']);

            return ['stocktake_id' => $id, 'replayed' => false];
        }, 3);
    }

    /**
     * Record counted quantities (C04.10/C04.11) and compute quantity / value deltas (C04.12/C04.13).
     *
     * @param  array<int|string, array{counted: string|int|float|null, note?: string|null}>  $counts
     */
    public function recordCounts(int $id, array $counts): int
    {
        return DB::transaction(function () use ($id, $counts): int {
            $stocktake = $this->lock($id);
            abort_unless($stocktake->status === 'counting', 409, 'Phiên kiểm kê không còn ở trạng thái kiểm đếm.');
            $updated = 0;
            foreach ($counts as $ingredientId => $row) {
                if (! isset($row['counted']) || $row['counted'] === '' || $row['counted'] === null) {
                    continue;
                }
                $line = DB::table('stocktake_lines as l')->join('ingredients as i', 'i.id', '=', 'l.ingredient_id')
                    ->where('l.stocktake_id', $id)->where('l.ingredient_id', (int) $ingredientId)
                    ->select('l.*', 'i.avg_cost')->first();
                abort_unless($line, 422, 'Nguyên liệu #'.$ingredientId.' không thuộc phiên kiểm kê.');
                $counted = InventoryService::decimalToMilli((string) $row['counted']);
                abort_if($counted < 0, 422, 'Số lượng đếm không được âm.');
                $delta = $counted - (int) $line->system_milli;
                DB::table('stocktake_lines')->where('id', $line->id)->update([
                    'counted_milli' => $counted,
                    'delta_milli' => $delta,
                    'value_delta' => $this->signedValue($delta, (string) $line->avg_cost),
                    'note' => isset($row['note']) && $row['note'] !== '' ? mb_substr((string) $row['note'], 0, 255) : $line->note,
                    'updated_at' => now(),
                ]);
                $updated++;
            }
            DB::table('stocktakes')->where('id', $id)->update(['updated_at' => now()]);

            return $updated;
        }, 3);
    }

    /**
     * C04.13: turn the counted differences into an adjustment proposal waiting for approval.
     */
    public function submit(int $id): void
    {
        DB::transaction(function () use ($id): void {
            $stocktake = $this->lock($id);
            if ($stocktake->status === 'submitted') {
                return;
            }
            abort_unless($stocktake->status === 'counting', 409, 'Chỉ phiên đang kiểm đếm mới được gửi duyệt.');
            DB::table('stocktakes')->where('id', $id)->update(['status' => 'submitted', 'updated_at' => now()]);
            $lines = DB::table('stocktake_lines')->where('stocktake_id', $id)->where('delta_milli', '!=', 0);
            AuditService::record('stocktake.submitted', 'stocktake', $id, [
                'diff_lines' => (clone $lines)->count(),
                'value_delta' => (int) (clone $lines)->sum('value_delta'),
            ]);
        }, 3);
    }

    /**
     * C04.14: manager approves and posts the differences exactly once.
     *
     * @return array{stocktake_id: int, replayed: bool, posted_lines: int}
     */
    public function approve(int $id, int $approverId): array
    {
        return DB::transaction(function () use ($id, $approverId): array {
            $stocktake = $this->lock($id);
            if ($stocktake->status === 'posted') {
                return ['stocktake_id' => $id, 'replayed' => true, 'posted_lines' => 0];
            }
            abort_unless($stocktake->status === 'submitted', 409, 'Chỉ đề nghị đang chờ duyệt mới được phê duyệt.');
            $warehouse = $this->ledger->activeWarehouse((int) $stocktake->warehouse_id);
            $type = $stocktake->kind === 'adjustment' ? 'adjustment' : 'stocktake';
            $label = self::KINDS[$stocktake->kind].' '.$stocktake->code.($stocktake->reason ? ': '.$stocktake->reason : '');

            $posted = 0;
            $lines = DB::table('stocktake_lines')->where('stocktake_id', $id)->where('delta_milli', '!=', 0)->orderBy('ingredient_id')->get();
            foreach ($lines as $line) {
                $ingredient = $this->ledger->lockIngredient((int) $line->ingredient_id);
                $delta = (int) $line->delta_milli;
                if ($delta > 0) {
                    $value = StockLedgerService::valueOf($delta, (string) $ingredient->avg_cost);
                    $this->ledger->increase($ingredient, (int) $warehouse->id, $delta, $value, $type, $label, ['lot_code' => $stocktake->code]);
                } else {
                    $result = $this->ledger->decrease($ingredient, (int) $warehouse->id, -$delta, $type, $label, [], true, null, true);
                    $value = -$result['cost'];
                }
                DB::table('stocktake_lines')->where('id', $line->id)->update(['value_delta' => $value, 'updated_at' => now()]);
                $posted++;
            }

            DB::table('stocktakes')->where('id', $id)->update([
                'status' => 'posted',
                'approved_by' => $approverId,
                'approved_at' => now(),
                'posted_at' => now(),
                'updated_at' => now(),
            ]);
            AuditService::record('stocktake.approved_posted', 'stocktake', $id, [
                'kind' => $stocktake->kind,
                'posted_lines' => $posted,
                'value_delta' => (int) DB::table('stocktake_lines')->where('stocktake_id', $id)->sum('value_delta'),
            ], branchId: $warehouse->branch_id !== null ? (int) $warehouse->branch_id : null);

            return ['stocktake_id' => $id, 'replayed' => false, 'posted_lines' => $posted];
        }, 3);
    }

    public function reject(int $id, int $approverId, string $reason): void
    {
        DB::transaction(function () use ($id, $approverId, $reason): void {
            $stocktake = $this->lock($id);
            if ($stocktake->status === 'rejected') {
                return;
            }
            abort_unless(in_array($stocktake->status, ['counting', 'submitted'], true), 409, 'Phiên đã ghi sổ không thể từ chối. Hãy lập điều chỉnh ngược.');
            DB::table('stocktakes')->where('id', $id)->update([
                'status' => 'rejected',
                'approved_by' => $approverId,
                'approved_at' => now(),
                'updated_at' => now(),
            ]);
            AuditService::record('stocktake.rejected', 'stocktake', $id, ['kind' => $stocktake->kind], reason: $reason);
        }, 3);
    }

    private function signedValue(int $delta, string $avgCost): int
    {
        $value = StockLedgerService::valueOf(abs($delta), $avgCost);

        return $delta < 0 ? -$value : $value;
    }

    private function existing(string $requestKey, int $actorId): ?int
    {
        $existing = DB::table('stocktakes')->where('request_key', $requestKey)->lockForUpdate()->first();
        if (! $existing) {
            return null;
        }
        abort_unless((int) $existing->created_by === $actorId, 409, 'Khóa chống trùng lặp đã được dùng cho phiên khác.');

        return (int) $existing->id;
    }

    private function insertHeader(string $kind, int $warehouseId, string $reason, string $requestKey, int $actorId, string $status): int
    {
        return DB::table('stocktakes')->insertGetId([
            'code' => DocumentSequenceService::next($kind === 'adjustment' ? 'DCK' : 'KK'),
            'warehouse_id' => $warehouseId,
            'kind' => $kind,
            'status' => $status,
            'reason' => mb_substr($reason, 0, 255),
            'request_key' => $requestKey,
            'created_by' => $actorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function lock(int $id): object
    {
        $stocktake = DB::table('stocktakes')->where('id', $id)->lockForUpdate()->first();
        abort_unless($stocktake, 404, 'Không tìm thấy phiên kiểm kê.');

        return $stocktake;
    }
}
