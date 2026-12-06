<?php

namespace App\Domains\Operations\Services\C06_Purchase;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\DocumentSequenceService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\InventoryService;
use App\Domains\Shared\RbacService;
use App\Support\StockLots;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * C06.01 (Tạo & duyệt/từ chối yêu cầu mua hàng) & C06.02 (Đề xuất nhập nguyên liệu sắp hết).
 */
final class PurchaseRequestService
{
    /**
     * @var array<string, string>
     */
    public const STATUS_LABELS = [
        'pending' => 'Chờ duyệt',
        'approved' => 'Đã duyệt',
        'rejected' => 'Từ chối',
        'ordered' => 'Đã lập đơn mua',
    ];

    /**
     * C06.01: List purchase requests with hydrated lines & actor names.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, object>
     */
    public function list(array $filters = []): Collection
    {
        $query = DB::table('purchase_requests as pr')
            ->orderByDesc('pr.id')
            ->limit(100);

        if (! empty($filters['status'])) {
            $query->where('pr.status', (string) $filters['status']);
        }

        $rows = $query->get();
        if ($rows->isEmpty()) {
            return collect();
        }

        $userIds = collect();
        foreach ($rows as $row) {
            foreach (['user_id', 'requested_by', 'approved_by'] as $col) {
                if (isset($row->{$col}) && $row->{$col} !== null) {
                    $userIds->push((int) $row->{$col});
                }
            }
        }
        $users = $userIds->isNotEmpty()
            ? DB::table('users')->whereIn('id', $userIds->unique()->all())->pluck('name', 'id')
            : collect();

        $ingredients = DB::table('ingredients')->get(['id', 'code', 'name', 'unit'])->keyBy('id');

        return $rows->map(function (object $row) use ($users, $ingredients): object {
            $meta = PurchaseSchema::getMeta('c06.pr.'.$row->id);
            $requesterId = $row->requested_by ?? $row->user_id ?? ($meta['requested_by'] ?? null);
            $approverId = $row->approved_by ?? ($meta['approved_by'] ?? null);

            $rawItems = $meta['items'] ?? null;
            if (! is_array($rawItems)) {
                if (isset($row->items) && is_string($row->items)) {
                    $rawItems = json_decode($row->items, true) ?: [];
                } elseif (isset($row->ingredient_id)) {
                    $rawItems = [[
                        'ingredient_id' => (int) $row->ingredient_id,
                        'quantity_milli' => (int) ($row->quantity_milli ?? 0),
                    ]];
                } else {
                    $rawItems = [];
                }
            }

            $hydratedItems = array_map(function (array $item) use ($ingredients): array {
                $ing = $ingredients->get((int) ($item['ingredient_id'] ?? 0));

                return [
                    'ingredient_id' => (int) ($item['ingredient_id'] ?? 0),
                    'ingredient_code' => $ing?->code,
                    'ingredient_name' => $ing?->name ?? ('NL #'.($item['ingredient_id'] ?? 0)),
                    'unit' => $ing?->unit ?? '',
                    'quantity_milli' => (int) ($item['quantity_milli'] ?? 0),
                ];
            }, $rawItems);

            $row->display_code = $row->code ?? ($meta['code'] ?? ('PR-'.$row->id));
            $row->requester_name = $requesterId !== null ? ($users[$requesterId] ?? 'Nhân viên #'.$requesterId) : '—';
            $row->approver_name = $approverId !== null ? ($users[$approverId] ?? 'Nhân viên #'.$approverId) : null;
            $row->display_reason = $row->reason ?? $row->note ?? ($meta['reason'] ?? '');
            $row->reject_reason = $row->rejection_reason ?? $row->rejected_reason ?? ($meta['reject_reason'] ?? null);
            $row->needed_on_display = $row->needed_on ?? $row->needed_by ?? ($meta['needed_on'] ?? null);
            $row->hydrated_items = $hydratedItems;

            return $row;
        });
    }

    /**
     * C06.01: Create a purchase request with auto code (PR-...) and idempotency.
     *
     * @param  array<string, mixed>  $data
     * @return array{request_id: int, code: string, status: string, _replayed: bool, message: string}
     */
    public function create(array $data, int $actorId, string $requestKey): array
    {
        $normalizedItems = [];
        $seenIngredients = [];
        foreach ($data['lines'] as $line) {
            $ingredientId = (int) $line['ingredient_id'];
            abort_if(isset($seenIngredients[$ingredientId]), 422, 'Không được chọn trùng nguyên liệu trong cùng yêu cầu mua hàng.');
            $seenIngredients[$ingredientId] = true;

            $quantityMilli = InventoryService::decimalToMilli((string) $line['quantity']);
            abort_if($quantityMilli <= 0, 422, 'Số lượng yêu cầu phải lớn hơn 0.');

            $normalizedItems[] = [
                'ingredient_id' => $ingredientId,
                'quantity_milli' => $quantityMilli,
            ];
        }

        $reason = trim((string) $data['reason']);
        $neededOn = ! empty($data['needed_on']) ? (string) $data['needed_on'] : null;

        $payload = [
            'reason' => $reason,
            'needed_on' => $neededOn,
            'lines' => $normalizedItems,
        ];

        $result = IdempotencyService::run(
            'c06.purchase_request.create',
            $requestKey,
            $payload,
            function () use ($normalizedItems, $reason, $neededOn, $actorId, $requestKey): array {
                $ingredientIds = array_column($normalizedItems, 'ingredient_id');
                $ingredients = DB::table('ingredients')->whereIn('id', $ingredientIds)->get()->keyBy('id');
                foreach ($normalizedItems as $item) {
                    $ing = $ingredients->get($item['ingredient_id']);
                    abort_unless($ing !== null, 422, 'Nguyên liệu không tồn tại.');
                    abort_unless((bool) $ing->active, 422, 'Nguyên liệu '.$ing->name.' đã ngừng sử dụng.');
                }

                $branchId = RbacService::defaultBranchId();
                $code = DocumentSequenceService::next('PR', $branchId);
                $now = now();
                $first = $normalizedItems[0];

                $insert = PurchaseSchema::filter('purchase_requests', [
                    'code' => $code,
                    'branch_id' => $branchId,
                    'user_id' => $actorId,
                    'requested_by' => $actorId,
                    'ingredient_id' => $first['ingredient_id'],
                    'quantity_milli' => $first['quantity_milli'],
                    'items' => json_encode($normalizedItems, JSON_UNESCAPED_UNICODE),
                    'lines' => json_encode($normalizedItems, JSON_UNESCAPED_UNICODE),
                    'reason' => mb_substr($reason, 0, 255),
                    'note' => mb_substr($reason, 0, 2000),
                    'needed_on' => $neededOn,
                    'needed_by' => $neededOn,
                    'status' => 'pending',
                    'request_key' => $requestKey,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $id = (int) DB::table('purchase_requests')->insertGetId($insert);

                PurchaseSchema::putMeta('c06.pr.'.$id, [
                    'code' => $code,
                    'requested_by' => $actorId,
                    'reason' => $reason,
                    'needed_on' => $neededOn,
                    'items' => $normalizedItems,
                ]);

                AuditService::record('purchase_request.created', 'purchase_request', $id, [
                    'code' => $code,
                    'line_count' => count($normalizedItems),
                    'reason' => $reason,
                ], branchId: $branchId, actorId: $actorId);

                return [
                    'resource_type' => 'purchase_request',
                    'resource_id' => $id,
                    'request_id' => $id,
                    'code' => $code,
                    'status' => 'pending',
                    'status_code' => 201,
                    'message' => 'Đã tạo yêu cầu mua hàng '.$code.'.',
                ];
            },
            actorId: $actorId
        );

        return [
            'request_id' => (int) $result['request_id'],
            'code' => (string) $result['code'],
            'status' => (string) $result['status'],
            '_replayed' => (bool) ($result['_replayed'] ?? false),
            'message' => (bool) ($result['_replayed'] ?? false)
                ? 'Yêu cầu mua hàng '.$result['code'].' đã được tạo trước đó.'
                : (string) $result['message'],
        ];
    }

    /**
     * C06.01: Approve a pending purchase request.
     *
     * @return array{request_id: int, status: string, replayed: bool, message: string}
     */
    public function approve(int $id, int $actorId, ?string $note = null): array
    {
        return DB::transaction(function () use ($id, $actorId, $note): array {
            $pr = DB::table('purchase_requests')->where('id', $id)->lockForUpdate()->first();
            abort_unless($pr !== null, 404, 'Không tìm thấy yêu cầu mua hàng.');

            if ($pr->status === 'approved') {
                return [
                    'request_id' => $id,
                    'status' => 'approved',
                    'replayed' => true,
                    'message' => 'Yêu cầu mua hàng đã được duyệt trước đó.',
                ];
            }

            abort_unless($pr->status === 'pending', 409, 'Chỉ có thể duyệt yêu cầu đang ở trạng thái chờ duyệt.');

            $update = PurchaseSchema::filter('purchase_requests', [
                'status' => 'approved',
                'approved_by' => $actorId,
                'approved_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('purchase_requests')->where('id', $id)->update($update);

            $meta = PurchaseSchema::getMeta('c06.pr.'.$id);
            $meta['approved_by'] = $actorId;
            $meta['approved_at'] = now()->toDateTimeString();
            if ($note !== null && trim($note) !== '') {
                $meta['approval_note'] = trim($note);
            }
            PurchaseSchema::putMeta('c06.pr.'.$id, $meta);

            AuditService::record('purchase_request.approved', 'purchase_request', $id, [
                'code' => $pr->code ?? ($meta['code'] ?? ('PR-'.$id)),
            ], before: ['status' => $pr->status], after: ['status' => 'approved'], reason: $note, branchId: RbacService::defaultBranchId(), actorId: $actorId);

            return [
                'request_id' => $id,
                'status' => 'approved',
                'replayed' => false,
                'message' => 'Đã phê duyệt yêu cầu mua hàng.',
            ];
        }, 3);
    }

    /**
     * C06.01: Reject a pending purchase request with reason.
     *
     * @return array{request_id: int, status: string, replayed: bool, message: string}
     */
    public function reject(int $id, int $actorId, string $reason): array
    {
        return DB::transaction(function () use ($id, $actorId, $reason): array {
            $pr = DB::table('purchase_requests')->where('id', $id)->lockForUpdate()->first();
            abort_unless($pr !== null, 404, 'Không tìm thấy yêu cầu mua hàng.');

            if ($pr->status === 'rejected') {
                return [
                    'request_id' => $id,
                    'status' => 'rejected',
                    'replayed' => true,
                    'message' => 'Yêu cầu mua hàng đã bị từ chối trước đó.',
                ];
            }

            abort_unless($pr->status === 'pending', 409, 'Chỉ có thể từ chối yêu cầu đang chờ duyệt.');

            $cleanReason = trim($reason);
            $update = PurchaseSchema::filter('purchase_requests', [
                'status' => 'rejected',
                'approved_by' => $actorId,
                'approved_at' => now(),
                'rejection_reason' => mb_substr($cleanReason, 0, 255),
                'rejected_reason' => mb_substr($cleanReason, 0, 255),
                'updated_at' => now(),
            ]);
            DB::table('purchase_requests')->where('id', $id)->update($update);

            $meta = PurchaseSchema::getMeta('c06.pr.'.$id);
            $meta['approved_by'] = $actorId;
            $meta['reject_reason'] = $cleanReason;
            PurchaseSchema::putMeta('c06.pr.'.$id, $meta);

            AuditService::record('purchase_request.rejected', 'purchase_request', $id, [
                'code' => $pr->code ?? ($meta['code'] ?? ('PR-'.$id)),
            ], before: ['status' => $pr->status], after: ['status' => 'rejected'], reason: $cleanReason, branchId: RbacService::defaultBranchId(), actorId: $actorId);

            return [
                'request_id' => $id,
                'status' => 'rejected',
                'replayed' => false,
                'message' => 'Đã từ chối yêu cầu mua hàng.',
            ];
        }, 3);
    }

    /**
     * C06.02: Suggest low-stock ingredients to reorder.
     *
     * Formula:
     * - available_milli = max(0, usable_stock_milli - reserved_milli)
     * - pending_po_milli = sum of unreceived quantities on purchase_orders with status in ('approved', 'partial')
     * - projected_milli = available_milli + pending_po_milli
     * - target_milli = max_stock_milli > low_stock_milli ? max_stock_milli : (low_stock_milli * 2)
     * - suggested_milli = max(0, target_milli - projected_milli)
     *
     * Only active ingredients with low_stock_milli > 0 and projected_milli <= low_stock_milli (and suggested_milli > 0) are suggested.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function reorderSuggestions(): Collection
    {
        $ingredients = DB::table('ingredients')
            ->where('active', true)
            ->where('low_stock_milli', '>', 0)
            ->orderBy('name')
            ->get();

        if ($ingredients->isEmpty()) {
            return collect();
        }

        $pendingByIngredient = $this->pendingOrderQuantitiesByIngredient();

        $suggestions = [];
        foreach ($ingredients as $ingredient) {
            $onHandMilli = (int) $ingredient->stock_milli;
            $usableMilli = $onHandMilli > 0 ? min($onHandMilli, StockLots::usable($ingredient)) : 0;
            $reservedMilli = (int) $ingredient->reserved_milli;
            $availableMilli = max(0, $usableMilli - $reservedMilli);
            $lowMilli = (int) $ingredient->low_stock_milli;
            $maxMilli = (int) ($ingredient->max_stock_milli ?? 0);
            $pendingPoMilli = $pendingByIngredient[(int) $ingredient->id] ?? 0;

            $projectedMilli = $availableMilli + $pendingPoMilli;
            if ($projectedMilli > $lowMilli) {
                continue;
            }

            $targetMilli = $maxMilli > $lowMilli ? $maxMilli : ($lowMilli * 2);
            $suggestedMilli = max(0, $targetMilli - $projectedMilli);
            if ($suggestedMilli <= 0) {
                continue;
            }

            $suggestions[] = [
                'ingredient_id' => (int) $ingredient->id,
                'code' => $ingredient->code,
                'name' => $ingredient->name,
                'unit' => $ingredient->unit,
                'on_hand_milli' => $onHandMilli,
                'reserved_milli' => $reservedMilli,
                'available_milli' => $availableMilli,
                'low_stock_milli' => $lowMilli,
                'max_stock_milli' => $maxMilli,
                'pending_po_milli' => $pendingPoMilli,
                'projected_milli' => $projectedMilli,
                'target_milli' => $targetMilli,
                'suggested_milli' => $suggestedMilli,
                'suggested_decimal' => InventoryService::milliToDecimal($suggestedMilli),
            ];
        }

        return collect($suggestions);
    }

    /**
     * Sum of remaining unreceived quantities per ingredient across approved & partial POs.
     *
     * @return array<int, int> ingredient_id => pending_milli
     */
    public function pendingOrderQuantitiesByIngredient(): array
    {
        $poLines = DB::table('purchase_order_lines as l')
            ->join('purchase_orders as p', 'p.id', '=', 'l.purchase_order_id')
            ->whereIn('p.status', ['approved', 'partial'])
            ->select('l.id', 'l.ingredient_id', 'l.quantity_milli')
            ->get();

        if ($poLines->isEmpty()) {
            return [];
        }

        $receivedByLine = DB::table('stock_document_lines as dl')
            ->join('stock_documents as d', 'd.id', '=', 'dl.stock_document_id')
            ->where('d.kind', 'receipt')
            ->where('d.status', 'posted')
            ->whereIn('dl.purchase_order_line_id', $poLines->pluck('id')->all())
            ->selectRaw('dl.purchase_order_line_id, COALESCE(SUM(dl.quantity_milli), 0) as received_milli')
            ->groupBy('dl.purchase_order_line_id')
            ->pluck('received_milli', 'purchase_order_line_id');

        $pending = [];
        foreach ($poLines as $line) {
            $ordered = (int) $line->quantity_milli;
            $received = (int) ($receivedByLine[$line->id] ?? 0);
            $remaining = max(0, $ordered - $received);
            if ($remaining > 0) {
                $ingId = (int) $line->ingredient_id;
                $pending[$ingId] = ($pending[$ingId] ?? 0) + $remaining;
            }
        }

        return $pending;
    }
}
