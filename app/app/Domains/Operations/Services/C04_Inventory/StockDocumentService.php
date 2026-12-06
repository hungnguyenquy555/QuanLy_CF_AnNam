<?php

namespace App\Domains\Operations\Services\C04_Inventory;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\InventoryService;
use App\Domains\Shared\RbacService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * C04.03, C04.04, C04.09, C04.20, C04.21, C04.22 — stock documents: draft -> posted (once) -> reversed by compensating movements.
 * Posted documents are never edited or deleted (BR-04); creation is idempotent on request_key (BR-06).
 */
final class StockDocumentService
{
    /**
     * Document kinds created by C04 (legacy kinds are only labelled).
     *
     * @var array<string, string>
     */
    public const KINDS = [
        'receipt' => 'Phiếu nhập kho',
        'issue' => 'Phiếu xuất kho',
        'transfer' => 'Chuyển kho',
        'damaged' => 'Hàng hỏng',
        'loss' => 'Đổ vỡ / thất thoát',
        'internal' => 'Sử dụng nội bộ',
    ];

    /**
     * @var array<string, string>
     */
    public const OTHER_KIND_LABELS = [
        'waste' => 'Hao hụt / hủy',
        'return' => 'Trả nhà cung cấp',
        'production' => 'Sản xuất bán thành phẩm',
    ];

    /**
     * Kinds that remove stock from the source warehouse.
     */
    public const OUTBOUND_KINDS = ['issue', 'damaged', 'loss', 'internal'];

    /**
     * Kinds that need a manager approval before posting (C04.21).
     */
    public const APPROVAL_KINDS = ['loss'];

    public function __construct(private readonly StockLedgerService $ledger) {}

    public static function label(string $kind): string
    {
        return self::KINDS[$kind] ?? self::OTHER_KIND_LABELS[$kind] ?? $kind;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, object>
     */
    public function list(array $filters = []): Collection
    {
        return DB::table('stock_documents as d')
            ->join('warehouses as w', 'w.id', '=', 'd.warehouse_id')
            ->leftJoin('warehouses as t', 't.id', '=', 'd.target_warehouse_id')
            ->leftJoin('users as u', 'u.id', '=', 'd.user_id')
            ->when($filters['kind'] ?? null, fn ($query, $kind) => $query->where('d.kind', $kind))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('d.status', $status))
            ->when($filters['warehouse_id'] ?? null, fn ($query, $warehouse) => $query->where('d.warehouse_id', (int) $warehouse))
            ->select('d.*', 'w.name as warehouse_name', 't.name as target_warehouse_name', 'u.name as user_name')
            ->orderByDesc('d.id')
            ->limit(200)
            ->get();
    }

    /**
     * @return array{document: object, lines: Collection<int, object>}
     */
    public function find(int $id): array
    {
        $document = DB::table('stock_documents as d')
            ->join('warehouses as w', 'w.id', '=', 'd.warehouse_id')
            ->leftJoin('warehouses as t', 't.id', '=', 'd.target_warehouse_id')
            ->leftJoin('users as u', 'u.id', '=', 'd.user_id')
            ->where('d.id', $id)
            ->select('d.*', 'w.name as warehouse_name', 't.name as target_warehouse_name', 'u.name as user_name')
            ->first();
        abort_unless($document, 404, 'Không tìm thấy phiếu kho.');

        $lines = DB::table('stock_document_lines as l')
            ->join('ingredients as i', 'i.id', '=', 'l.ingredient_id')
            ->leftJoin('stock_lots as s', 's.id', '=', 'l.stock_lot_id')
            ->where('l.stock_document_id', $id)
            ->select('l.*', 'i.name as ingredient_name', 'i.code as ingredient_code', 'i.unit', 's.code as lot_code_current')
            ->orderBy('l.id')
            ->get();

        return ['document' => $document, 'lines' => $lines];
    }

    /**
     * Create a draft document (idempotent on request_key), optionally posting it in the same request.
     *
     * @param  array<string, mixed>  $data
     * @return array{document_id: int, status: string, replayed: bool, message: string}
     */
    public function create(array $data, int $actorId, bool $canApprove = false): array
    {
        $kind = (string) $data['kind'];
        abort_unless(isset(self::KINDS[$kind]), 422, 'Loại phiếu kho không hợp lệ.');

        [$documentId, $replayed] = DB::transaction(function () use ($data, $kind, $actorId): array {
            $existing = DB::table('stock_documents')->where('request_key', $data['request_key'])->lockForUpdate()->first();
            if ($existing) {
                abort_unless((int) $existing->user_id === $actorId && $existing->kind === $kind, 409, 'Khóa chống trùng lặp đã được dùng cho phiếu khác.');

                return [(int) $existing->id, true];
            }

            $warehouse = $this->ledger->activeWarehouse((int) $data['warehouse_id']);
            $targetId = null;
            if ($kind === 'transfer') {
                $targetId = (int) ($data['target_warehouse_id'] ?? 0);
                abort_if($targetId === 0 || $targetId === (int) $warehouse->id, 422, 'Chọn kho nhận khác kho xuất.');
                $this->ledger->activeWarehouse($targetId);
            }

            $reason = trim((string) $data['reason']);
            if ($kind === 'internal') {
                $reason = 'Mục đích: '.trim((string) ($data['purpose'] ?? '')).' · '.$reason;
            }
            if (! empty($data['reference'])) {
                $reason .= ' · Chứng từ: '.trim((string) $data['reference']);
            }

            $id = DB::table('stock_documents')->insertGetId([
                'kind' => $kind,
                'status' => 'draft',
                'warehouse_id' => $warehouse->id,
                'target_warehouse_id' => $targetId,
                'supplier_id' => $kind === 'receipt' ? ($data['supplier_id'] ?? null) : null,
                'user_id' => $actorId,
                'request_key' => $data['request_key'],
                'reason' => mb_substr($reason, 0, 200),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($data['lines'] as $line) {
                $ingredient = DB::table('ingredients')->find((int) $line['ingredient_id']);
                abort_unless($ingredient, 422, 'Không tìm thấy nguyên liệu.');
                abort_unless((bool) $ingredient->active, 422, 'Nguyên liệu '.$ingredient->name.' đã ngừng sử dụng.');
                $quantityMilli = InventoryService::decimalToMilli((string) $line['quantity']);
                abort_if($quantityMilli <= 0, 422, 'Số lượng phải lớn hơn 0.');

                $lotId = ! empty($line['stock_lot_id']) ? (int) $line['stock_lot_id'] : null;
                if ($lotId !== null) {
                    abort_unless(
                        DB::table('stock_lots')->where('id', $lotId)->where('ingredient_id', $ingredient->id)->where('warehouse_id', $warehouse->id)->exists(),
                        422,
                        'Lô đã chọn không thuộc nguyên liệu '.$ingredient->name.' trong kho xuất.'
                    );
                }
                $expiresOn = $line['expires_on'] ?? null;
                if ($kind === 'receipt') {
                    abort_unless(isset($line['total_cost']) && $line['total_cost'] !== '', 422, 'Phiếu nhập cần thành tiền cho từng dòng.');
                    abort_if($expiresOn && $expiresOn < now()->toDateString(), 422, 'Không nhập lô đã hết hạn.');
                }

                DB::table('stock_document_lines')->insert([
                    'stock_document_id' => $id,
                    'ingredient_id' => $ingredient->id,
                    'stock_lot_id' => $kind === 'receipt' ? null : $lotId,
                    'quantity_milli' => $quantityMilli,
                    'total_cost' => $kind === 'receipt' ? (int) $line['total_cost'] : 0,
                    'lot_code' => $kind === 'receipt' && ! empty($line['lot_code']) ? trim((string) $line['lot_code']) : null,
                    'expires_on' => $kind === 'receipt' ? $expiresOn : null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            AuditService::record('stock.document_created', 'stock_document', $id, [
                'kind' => $kind,
                'warehouse_id' => (int) $warehouse->id,
                'line_count' => count($data['lines']),
            ], branchId: $warehouse->branch_id !== null ? (int) $warehouse->branch_id : null);

            return [$id, false];
        }, 3);

        if (! empty($data['post_now'])) {
            return $this->post($documentId, $canApprove) + ['replayed' => $replayed];
        }

        $status = (string) DB::table('stock_documents')->where('id', $documentId)->value('status');

        return [
            'document_id' => $documentId,
            'status' => $status,
            'replayed' => $replayed,
            'message' => $replayed ? 'Phiếu #'.$documentId.' đã được tạo trước đó.' : 'Đã lưu phiếu nháp #'.$documentId.'. Kho chưa thay đổi.',
        ];
    }

    /**
     * Post a draft exactly once (C04.03/04/09/20/21/22). Re-posting a posted document changes nothing.
     *
     * @return array{document_id: int, status: string, replayed: bool, message: string}
     */
    public function post(int $id, bool $canApprove): array
    {
        return DB::transaction(function () use ($id, $canApprove): array {
            $document = DB::table('stock_documents')->where('id', $id)->lockForUpdate()->first();
            abort_unless($document, 404, 'Không tìm thấy phiếu kho.');
            if ($document->status === 'posted') {
                return ['document_id' => $id, 'status' => 'posted', 'replayed' => true, 'message' => 'Phiếu #'.$id.' đã ghi sổ trước đó.'];
            }
            abort_unless($document->status === 'draft', 409, 'Chỉ phiếu nháp mới được ghi sổ.');
            abort_unless(isset(self::KINDS[$document->kind]), 409, 'Loại phiếu này được ghi sổ ở màn hình khác.');
            abort_if(in_array($document->kind, self::APPROVAL_KINDS, true) && ! $canApprove, 403, 'Phiếu thất thoát cần quản lý phê duyệt trước khi ghi sổ.');

            $warehouse = $this->ledger->activeWarehouse((int) $document->warehouse_id);
            if ($document->kind === 'transfer') {
                $this->ledger->activeWarehouse((int) $document->target_warehouse_id);
            }

            $lines = DB::table('stock_document_lines')->where('stock_document_id', $id)->orderBy('ingredient_id')->orderBy('id')->get();
            $label = self::label($document->kind).' #'.$id.': '.$document->reason;
            foreach ($lines as $line) {
                $ingredient = $this->ledger->lockIngredient((int) $line->ingredient_id);
                $quantity = (int) $line->quantity_milli;
                $links = ['stock_document_id' => $id];

                if ($document->kind === 'receipt') {
                    $lotCode = $line->lot_code ?: 'PN-'.$id.'-'.$line->id;
                    $result = $this->ledger->increase($ingredient, (int) $warehouse->id, $quantity, (int) $line->total_cost, 'purchase', $label, $links + [
                        'lot_code' => $lotCode,
                        'expires_on' => $line->expires_on,
                    ]);
                    DB::table('stock_document_lines')->where('id', $line->id)->update([
                        'stock_lot_id' => $result['lot_id'],
                        'lot_code' => $lotCode,
                        'updated_at' => now(),
                    ]);

                    continue;
                }

                if ($document->kind === 'transfer') {
                    $result = $this->ledger->transfer($ingredient, (int) $warehouse->id, (int) $document->target_warehouse_id, $quantity, $label, $links, $line->stock_lot_id ? (int) $line->stock_lot_id : null);
                } else {
                    $result = $this->ledger->decrease(
                        $ingredient,
                        (int) $warehouse->id,
                        $quantity,
                        $document->kind,
                        $label,
                        $links,
                        true,
                        $line->stock_lot_id ? (int) $line->stock_lot_id : null,
                        in_array($document->kind, ['damaged', 'loss'], true)
                    );
                }
                DB::table('stock_document_lines')->where('id', $line->id)->update([
                    'total_cost' => $result['cost'],
                    'lot_snapshot' => json_encode($result['lots'], JSON_UNESCAPED_UNICODE),
                    'updated_at' => now(),
                ]);
            }

            DB::table('stock_documents')->where('id', $id)->update(['status' => 'posted', 'posted_at' => now(), 'updated_at' => now()]);
            AuditService::record('stock.document_posted', 'stock_document', $id, [
                'kind' => $document->kind,
                'warehouse_id' => (int) $document->warehouse_id,
                'line_count' => $lines->count(),
            ], branchId: $warehouse->branch_id !== null ? (int) $warehouse->branch_id : null);

            return ['document_id' => $id, 'status' => 'posted', 'replayed' => false, 'message' => 'Đã ghi sổ '.mb_strtolower(self::label($document->kind)).' #'.$id.'.'];
        }, 3);
    }

    /**
     * Cancel a draft (no stock effect). Posted documents can only be reversed.
     */
    public function cancel(int $id, string $reason): void
    {
        DB::transaction(function () use ($id, $reason): void {
            $document = DB::table('stock_documents')->where('id', $id)->lockForUpdate()->first();
            abort_unless($document, 404, 'Không tìm thấy phiếu kho.');
            if ($document->status === 'cancelled') {
                return;
            }
            abort_unless($document->status === 'draft', 409, 'Phiếu đã ghi sổ không được hủy. Hãy lập bút toán đảo.');
            DB::table('stock_documents')->where('id', $id)->update([
                'status' => 'cancelled',
                'reverse_reason' => mb_substr($reason, 0, 200),
                'updated_at' => now(),
            ]);
            AuditService::record('stock.document_cancelled', 'stock_document', $id, ['kind' => $document->kind], reason: $reason, branchId: RbacService::defaultBranchId());
        }, 3);
    }

    /**
     * Reverse a posted receipt / outbound document with compensating movements (BR-04). Transfers need a return transfer.
     *
     * @return array{document_id: int, status: string, replayed: bool, message: string}
     */
    public function reverse(int $id, string $reason): array
    {
        return DB::transaction(function () use ($id, $reason): array {
            $document = DB::table('stock_documents')->where('id', $id)->lockForUpdate()->first();
            abort_unless($document, 404, 'Không tìm thấy phiếu kho.');
            if ($document->status === 'reversed') {
                return ['document_id' => $id, 'status' => 'reversed', 'replayed' => true, 'message' => 'Phiếu #'.$id.' đã được đảo trước đó.'];
            }
            abort_unless($document->status === 'posted', 409, 'Chỉ phiếu đã ghi sổ mới được đảo.');
            abort_unless(
                $document->kind === 'receipt' || in_array($document->kind, self::OUTBOUND_KINDS, true),
                409,
                'Phiếu chuyển kho / sản xuất cần lập phiếu ngược chiều để giữ dấu vết các kho.'
            );

            $label = 'Đảo phiếu #'.$id.': '.$reason;
            foreach (DB::table('stock_document_lines')->where('stock_document_id', $id)->orderBy('ingredient_id')->orderBy('id')->get() as $line) {
                $ingredient = $this->ledger->lockIngredient((int) $line->ingredient_id);
                if ($document->kind === 'receipt') {
                    abort_unless($line->stock_lot_id, 409, 'Phiếu nhập thiếu thông tin lô để đảo.');
                    $this->ledger->removeReceivedLot($ingredient, (int) $line->stock_lot_id, (int) $line->quantity_milli, (int) $line->total_cost, $label, ['stock_document_id' => $id]);

                    continue;
                }

                $lots = json_decode((string) ($line->lot_snapshot ?? '[]'), true) ?: [];
                abort_if($lots === [], 409, 'Phiếu thiếu lịch sử lô xuất để đảo an toàn.');
                $restored = 0;
                $quantity = max(1, (int) $line->quantity_milli);
                foreach ($lots as $lot) {
                    $before = $restored;
                    $restored += (int) $lot['quantity_milli'];
                    $cost = intdiv((int) $line->total_cost * $restored, $quantity) - intdiv((int) $line->total_cost * $before, $quantity);
                    $ingredient = $this->ledger->lockIngredient((int) $line->ingredient_id);
                    $this->ledger->increase($ingredient, (int) $lot['warehouse_id'], (int) $lot['quantity_milli'], $cost, 'reversal', $label, [
                        'stock_document_id' => $id,
                        'restore_lot_id' => (int) $lot['restore_lot_id'],
                    ]);
                }
            }

            DB::table('stock_documents')->where('id', $id)->update([
                'status' => 'reversed',
                'reversed_at' => now(),
                'reverse_reason' => mb_substr($reason, 0, 200),
                'updated_at' => now(),
            ]);
            AuditService::record('stock.document_reversed', 'stock_document', $id, ['kind' => $document->kind], reason: $reason, branchId: RbacService::defaultBranchId());

            return ['document_id' => $id, 'status' => 'reversed', 'replayed' => false, 'message' => 'Đã đảo phiếu #'.$id.' bằng bút toán ngược.'];
        }, 3);
    }
}
