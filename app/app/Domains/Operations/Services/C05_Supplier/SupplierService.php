<?php

namespace App\Domains\Operations\Services\C05_Supplier;

use App\Domains\Operations\Services\C02_Ingredient\IngredientUnitService;
use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Core Supplier Master, Contacts, Protected Bank Info, Ingredient Catalog Linking,
 * Purchase History, Private Purchase Documents, and Quality Evaluations (C05.01..C05.11).
 */
final class SupplierService
{
    public const DOCUMENT_KINDS = [
        'invoice' => 'Hóa đơn mua hàng',
        'receipt' => 'Biên bản / phiếu giao nhận',
        'contract' => 'Hợp đồng / phụ lục',
        'other' => 'Chứng từ khác',
    ];

    public function __construct(
        private readonly SupplierDebtService $debts,
        private readonly SupplierQuoteService $quotes,
    ) {}

    /**
     * List suppliers with filters. Financial fields are strictly redacted when $includeFinance is false.
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *   suppliers: list<array<string, mixed>>,
     *   stats: array<string, mixed>,
     *   filters: array<string, mixed>
     * }
     */
    public function list(array $filters, bool $includeFinance): array
    {
        $q = isset($filters['q']) ? trim((string) $filters['q']) : '';
        $status = isset($filters['status']) ? trim((string) $filters['status']) : 'all';
        $ingredientId = isset($filters['ingredient_id']) && $filters['ingredient_id'] !== '' ? (int) $filters['ingredient_id'] : null;

        $query = DB::table('suppliers')->orderByDesc('active')->orderBy('name');

        if ($status === 'active') {
            $query->where('active', true);
        } elseif ($status === 'inactive') {
            $query->where('active', false);
        }

        if ($q !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $q).'%';
            $query->where(function ($sub) use ($like): void {
                $sub->where('code', 'like', $like)
                    ->orWhere('name', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhere('tax_code', 'like', $like);
            });
        }

        $rows = $query->get();
        $allIngredients = SupplierSettingsStore::allSupplierIngredients();

        $dueIndex = [];
        $dueSummary = null;
        if ($includeFinance) {
            $dueSummary = $this->debts->dueSchedule();
            foreach ($dueSummary['suppliers'] as $entry) {
                $dueIndex[(int) $entry['supplier']->id] = $entry;
            }
        }

        $items = [];
        $activeCount = 0;
        $inactiveCount = 0;

        foreach ($rows as $row) {
            $sid = (int) $row->id;
            $mapped = $allIngredients[(string) $sid] ?? [];
            if ($ingredientId !== null && ! array_key_exists((string) $ingredientId, $mapped)) {
                continue;
            }

            if ($row->active) {
                $activeCount++;
            } else {
                $inactiveCount++;
            }

            $profile = SupplierSettingsStore::getProfile($sid);
            $evalSummary = $this->evaluationSummary($sid);
            $dueEntry = $includeFinance ? ($dueIndex[$sid] ?? null) : null;

            $items[] = [
                'id' => $sid,
                'code' => (string) $row->code,
                'name' => (string) $row->name,
                'phone' => $row->phone,
                'email' => $row->email,
                'address' => $row->address,
                'tax_code' => $row->tax_code,
                'note' => $row->note,
                'active' => (bool) $row->active,
                'contacts_count' => count($profile['contacts']),
                'ingredients_count' => count($mapped),
                'evaluation_summary' => $evalSummary,
                // Strictly redacted when !$includeFinance:
                'balance' => $includeFinance && $dueEntry ? $dueEntry['balance']['balance'] : null,
                'balance_formatted' => $includeFinance && $dueEntry ? $dueEntry['balance']['balance_formatted'] : null,
                'alert_status' => $includeFinance && $dueEntry ? $dueEntry['alert_status'] : null,
                'nearest_due_on' => $includeFinance && $dueEntry ? $dueEntry['nearest_due_on'] : null,
                'payment_terms' => $includeFinance ? $profile['payment_terms'] : null,
                'bank' => $includeFinance ? $profile['bank'] : null,
                'created_at' => (string) $row->created_at,
            ];
        }

        $stats = [
            'total' => count($items),
            'active' => $activeCount,
            'inactive' => $inactiveCount,
            'total_payable' => $includeFinance && $dueSummary ? $dueSummary['total_payable'] : null,
            'total_receivable' => $includeFinance && $dueSummary ? $dueSummary['total_receivable'] : null,
            'overdue_count' => $includeFinance && $dueSummary ? $dueSummary['overdue_count'] : null,
            'due_soon_count' => $includeFinance && $dueSummary ? $dueSummary['due_soon_count'] : null,
        ];

        return [
            'suppliers' => $items,
            'stats' => $stats,
            'filters' => [
                'q' => $q,
                'status' => $status,
                'ingredient_id' => $ingredientId,
            ],
        ];
    }

    /**
     * Full supplier detail with strict finance redaction when $includeFinance is false.
     *
     * @return array<string, mixed>
     */
    public function detail(int $id, bool $includeFinance): array
    {
        $supplier = DB::table('suppliers')->find($id);
        abort_unless($supplier !== null, 404, 'Không tìm thấy nhà cung cấp.');

        $profile = SupplierSettingsStore::getProfile($id);
        $mappedIngredients = $this->linkedIngredients($id);
        $quotes = $this->quotes->quoteHistory($id, null, 100);
        $history = $this->purchaseHistory($id, $includeFinance);
        $documents = $this->documentsForSupplier($id);
        $evaluations = $this->evaluationsForSupplier($id);

        $balance = null;
        $payments = null;
        $due = null;
        if ($includeFinance) {
            $balance = $this->debts->balance($id);
            $payments = $this->debts->paymentHistory($id, 100);
            $due = $this->debts->dueSchedule($id);
        }

        return [
            'supplier' => $supplier,
            'contacts' => $profile['contacts'],
            'bank' => $includeFinance ? $profile['bank'] : null,
            'payment_terms' => $includeFinance ? $profile['payment_terms'] : null,
            'linked_ingredients' => $mappedIngredients,
            'quotes' => $quotes,
            'purchase_orders' => $history['purchase_orders'],
            'stock_documents' => $history['stock_documents'],
            'documents' => $documents,
            'evaluations' => $evaluations['items'],
            'evaluation_summary' => $evaluations['summary'],
            'balance' => $balance,
            'payments' => $payments,
            'due' => $due,
            'has_history' => $this->hasDocumentsOrHistory($id),
        ];
    }

    /**
     * C05.01: Create a new supplier with unique code and optional idempotency.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, ?string $idempotencyKey = null): object
    {
        $code = mb_strtoupper(trim((string) $data['code']));
        $payload = [
            'code' => $code,
            'name' => trim((string) $data['name']),
            'phone' => isset($data['phone']) && trim((string) $data['phone']) !== '' ? trim((string) $data['phone']) : null,
            'email' => isset($data['email']) && trim((string) $data['email']) !== '' ? trim((string) $data['email']) : null,
            'address' => isset($data['address']) && trim((string) $data['address']) !== '' ? trim((string) $data['address']) : null,
            'tax_code' => isset($data['tax_code']) && trim((string) $data['tax_code']) !== '' ? trim((string) $data['tax_code']) : null,
            'note' => isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null,
            'active' => array_key_exists('active', $data) ? (bool) $data['active'] : true,
        ];

        $execute = function () use ($payload): array {
            $id = (int) DB::table('suppliers')->insertGetId($payload + [
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            AuditService::record(
                action: 'supplier.created',
                subjectType: 'supplier',
                subjectId: $id,
                after: $payload,
            );

            return ['id' => $id, 'resource_type' => 'supplier', 'resource_id' => $id, 'status_code' => 201];
        };

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $result = IdempotencyService::run('c05.supplier.create', $idempotencyKey, $payload, $execute);

            return $this->normalizeSupplierRow(DB::table('suppliers')->find((int) $result['id']));
        }

        $result = DB::transaction($execute, 3);

        return $this->normalizeSupplierRow(DB::table('suppliers')->find((int) $result['id']));
    }

    /**
     * C05.02: Update supplier basic details (address, tax_code, note, contact info).
     *
     * @param  array<string, mixed>  $data
     */
    public function update(int $id, array $data): object
    {
        return DB::transaction(function () use ($id, $data): object {
            $existing = DB::table('suppliers')->where('id', $id)->lockForUpdate()->first();
            abort_unless($existing !== null, 404, 'Không tìm thấy nhà cung cấp.');

            $updated = [
                'code' => mb_strtoupper(trim((string) $data['code'])),
                'name' => trim((string) $data['name']),
                'phone' => isset($data['phone']) && trim((string) $data['phone']) !== '' ? trim((string) $data['phone']) : null,
                'email' => isset($data['email']) && trim((string) $data['email']) !== '' ? trim((string) $data['email']) : null,
                'address' => isset($data['address']) && trim((string) $data['address']) !== '' ? trim((string) $data['address']) : null,
                'tax_code' => isset($data['tax_code']) && trim((string) $data['tax_code']) !== '' ? trim((string) $data['tax_code']) : null,
                'note' => isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null,
            ];

            DB::table('suppliers')->where('id', $id)->update($updated + ['updated_at' => now()]);

            AuditService::record(
                action: 'supplier.updated',
                subjectType: 'supplier',
                subjectId: $id,
                before: (array) $existing,
                after: $updated,
            );

            return $this->normalizeSupplierRow(DB::table('suppliers')->find($id));
        }, 3);
    }

    /**
     * C05.03: Deactivate (ngừng hợp tác) or reactivate supplier while preserving all orders, receipts, and debts.
     */
    public function setActive(int $id, bool $active, ?string $reason = null): object
    {
        return DB::transaction(function () use ($id, $active, $reason): object {
            $existing = DB::table('suppliers')->where('id', $id)->lockForUpdate()->first();
            abort_unless($existing !== null, 404, 'Không tìm thấy nhà cung cấp.');

            DB::table('suppliers')->where('id', $id)->update([
                'active' => $active,
                'updated_at' => now(),
            ]);

            AuditService::record(
                action: $active ? 'supplier.activated' : 'supplier.deactivated',
                subjectType: 'supplier',
                subjectId: $id,
                before: ['active' => (bool) $existing->active],
                after: ['active' => $active],
                reason: $reason,
            );

            return $this->normalizeSupplierRow(DB::table('suppliers')->find($id));
        }, 3);
    }

    private function normalizeSupplierRow(object $row): object
    {
        $row->id = (int) $row->id;
        $row->active = (bool) $row->active;

        return $row;
    }

    /**
     * C05.03: Hard delete is strictly blocked (409) if supplier has any purchase orders, stock documents,
     * payments, quotes, evaluations, or attached documents.
     */
    public function delete(int $id): void
    {
        DB::transaction(function () use ($id): void {
            $existing = DB::table('suppliers')->where('id', $id)->lockForUpdate()->first();
            abort_unless($existing !== null, 404, 'Không tìm thấy nhà cung cấp.');

            abort_if(
                $this->hasDocumentsOrHistory($id),
                409,
                'Không thể xóa nhà cung cấp đã phát sinh chứng từ mua hàng, nhập kho, thanh toán hoặc báo giá. Hãy chọn ngừng hợp tác để giữ nguyên lịch sử.'
            );

            DB::table('suppliers')->where('id', $id)->delete();
            SupplierSettingsStore::deleteProfile($id);

            AuditService::record(
                action: 'supplier.deleted',
                subjectType: 'supplier',
                subjectId: $id,
                before: (array) $existing,
            );
        }, 3);
    }

    public function hasDocumentsOrHistory(int $supplierId): bool
    {
        if (DB::table('purchase_orders')->where('supplier_id', $supplierId)->exists()) {
            return true;
        }
        if (DB::table('stock_documents')->where('supplier_id', $supplierId)->exists()) {
            return true;
        }
        if (DB::table('supplier_payments')->where('supplier_id', $supplierId)->exists()) {
            return true;
        }
        if (DB::table('supplier_quotes')->where('supplier_id', $supplierId)->exists()) {
            return true;
        }
        if (SupplierSettingsStore::columns('supplier_evaluations') !== []
            && DB::table('supplier_evaluations')->where('supplier_id', $supplierId)->exists()) {
            return true;
        }

        return $this->documentsForSupplier($supplierId) !== [];
    }

    /**
     * C05.04: Add or update a contact person for a supplier.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function saveContact(int $supplierId, array $data): array
    {
        $supplier = DB::table('suppliers')->find($supplierId);
        abort_unless($supplier !== null, 404, 'Không tìm thấy nhà cung cấp.');

        $profile = SupplierSettingsStore::getProfile($supplierId);
        $contacts = $profile['contacts'];
        $contactId = isset($data['contact_id']) && trim((string) $data['contact_id']) !== ''
            ? trim((string) $data['contact_id'])
            : (string) Str::uuid();
        $isPrimary = ! empty($data['is_primary']);

        if ($isPrimary) {
            foreach ($contacts as &$c) {
                $c['is_primary'] = false;
            }
            unset($c);
        }

        $entry = [
            'id' => $contactId,
            'name' => trim((string) $data['name']),
            'role' => isset($data['role']) && trim((string) $data['role']) !== '' ? trim((string) $data['role']) : null,
            'phone' => isset($data['phone']) && trim((string) $data['phone']) !== '' ? trim((string) $data['phone']) : null,
            'email' => isset($data['email']) && trim((string) $data['email']) !== '' ? trim((string) $data['email']) : null,
            'is_primary' => $isPrimary,
            'note' => isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null,
            'updated_at' => now()->toDateTimeString(),
        ];

        $replaced = false;
        foreach ($contacts as $idx => $existing) {
            if (($existing['id'] ?? '') === $contactId) {
                $contacts[$idx] = $entry;
                $replaced = true;
                break;
            }
        }
        if (! $replaced) {
            $contacts[] = $entry;
        }

        $profile['contacts'] = array_values($contacts);
        SupplierSettingsStore::saveProfile($supplierId, $profile);

        AuditService::record(
            action: 'supplier.contact_saved',
            subjectType: 'supplier',
            subjectId: $supplierId,
            details: ['contact_id' => $contactId, 'name' => $entry['name'], 'is_primary' => $isPrimary],
        );

        return $entry;
    }

    /**
     * C05.04: Remove a contact person from a supplier.
     */
    public function deleteContact(int $supplierId, string $contactId): void
    {
        $supplier = DB::table('suppliers')->find($supplierId);
        abort_unless($supplier !== null, 404, 'Không tìm thấy nhà cung cấp.');

        $profile = SupplierSettingsStore::getProfile($supplierId);
        $beforeCount = count($profile['contacts']);
        $profile['contacts'] = array_values(array_filter(
            $profile['contacts'],
            fn (array $c): bool => ($c['id'] ?? '') !== $contactId
        ));

        abort_if(count($profile['contacts']) === $beforeCount, 404, 'Không tìm thấy đầu mối liên hệ.');

        SupplierSettingsStore::saveProfile($supplierId, $profile);

        AuditService::record(
            action: 'supplier.contact_deleted',
            subjectType: 'supplier',
            subjectId: $supplierId,
            details: ['contact_id' => $contactId],
        );
    }

    /**
     * C05.04: Update protected bank/payment account details (ONLY owner / accountant).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function updateBankInfo(int $supplierId, array $data): array
    {
        $supplier = DB::table('suppliers')->find($supplierId);
        abort_unless($supplier !== null, 404, 'Không tìm thấy nhà cung cấp.');

        $profile = SupplierSettingsStore::getProfile($supplierId);
        $before = $profile['bank'];

        $accountNumber = trim((string) $data['account_number']);
        $maskedAccount = strlen($accountNumber) > 4
            ? str_repeat('*', strlen($accountNumber) - 4).substr($accountNumber, -4)
            : $accountNumber;

        $bank = [
            'bank_name' => trim((string) $data['bank_name']),
            'account_number' => $accountNumber,
            'account_number_masked' => $maskedAccount,
            'account_holder' => mb_strtoupper(trim((string) $data['account_holder'])),
            'branch' => isset($data['branch']) && trim((string) $data['branch']) !== '' ? trim((string) $data['branch']) : null,
            'updated_by' => Auth::guard('web')->id(),
            'updated_at' => now()->toDateTimeString(),
        ];

        $profile['bank'] = $bank;
        SupplierSettingsStore::saveProfile($supplierId, $profile);

        AuditService::record(
            action: 'supplier.bank_updated',
            subjectType: 'supplier',
            subjectId: $supplierId,
            before: $before ? ['bank_name' => $before['bank_name'] ?? null, 'account_number_masked' => $before['account_number_masked'] ?? null] : null,
            after: ['bank_name' => $bank['bank_name'], 'account_number_masked' => $maskedAccount, 'account_holder' => $bank['account_holder']],
        );

        return $bank;
    }

    /**
     * C05.05: Link an internal ingredient with a supplier SKU & purchasing metadata.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function syncIngredient(int $supplierId, array $data): array
    {
        $supplier = DB::table('suppliers')->find($supplierId);
        abort_unless($supplier !== null, 404, 'Không tìm thấy nhà cung cấp.');

        $ingredientId = (int) $data['ingredient_id'];
        $ingredient = DB::table('ingredients')->find($ingredientId);
        abort_unless($ingredient !== null, 404, 'Không tìm thấy nguyên liệu.');

        $purchaseUnit = isset($data['purchase_unit']) && trim((string) $data['purchase_unit']) !== ''
            ? trim((string) $data['purchase_unit'])
            : null;
        $conversionFactor = isset($data['conversion_factor']) && trim((string) $data['conversion_factor']) !== ''
            ? IngredientUnitService::normalizeDecimalString((string) $data['conversion_factor'])
            : null;

        if ($purchaseUnit !== null || $conversionFactor !== null) {
            IngredientUnitService::assertCompatibleUnits((string) $ingredient->unit, $purchaseUnit, $conversionFactor);
        }

        $minOrderQty = isset($data['min_order_qty']) && trim((string) $data['min_order_qty']) !== ''
            ? IngredientUnitService::normalizeDecimalString((string) $data['min_order_qty'])
            : null;
        if ($minOrderQty !== null) {
            abort_if(bccomp($minOrderQty, '0', 3) <= 0, 422, 'Số lượng đặt tối thiểu phải lớn hơn 0.');
        }

        $entry = [
            'ingredient_id' => $ingredientId,
            'supplier_sku' => mb_strtoupper(trim((string) $data['supplier_sku'])),
            'purchase_unit' => $purchaseUnit,
            'conversion_factor' => $conversionFactor,
            'lead_time_days' => isset($data['lead_time_days']) && $data['lead_time_days'] !== '' ? max(0, (int) $data['lead_time_days']) : null,
            'min_order_qty' => $minOrderQty,
            'note' => isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null,
            'updated_at' => now()->toDateTimeString(),
        ];

        $items = SupplierSettingsStore::getSupplierIngredients($supplierId);
        $items[$ingredientId] = $entry;
        SupplierSettingsStore::saveSupplierIngredients($supplierId, $items);

        AuditService::record(
            action: 'supplier.ingredient_linked',
            subjectType: 'supplier',
            subjectId: $supplierId,
            details: $entry,
        );

        return $entry + [
            'ingredient_name' => (string) $ingredient->name,
            'ingredient_code' => $ingredient->code,
            'base_unit' => (string) $ingredient->unit,
        ];
    }

    /**
     * C05.05: Unlink an ingredient from a supplier.
     */
    public function removeIngredient(int $supplierId, int $ingredientId): void
    {
        $supplier = DB::table('suppliers')->find($supplierId);
        abort_unless($supplier !== null, 404, 'Không tìm thấy nhà cung cấp.');

        $items = SupplierSettingsStore::getSupplierIngredients($supplierId);
        abort_unless(isset($items[$ingredientId]), 404, 'Nguyên liệu chưa được gắn với nhà cung cấp này.');

        unset($items[$ingredientId]);
        SupplierSettingsStore::saveSupplierIngredients($supplierId, $items);

        AuditService::record(
            action: 'supplier.ingredient_unlinked',
            subjectType: 'supplier',
            subjectId: $supplierId,
            details: ['ingredient_id' => $ingredientId],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function linkedIngredients(int $supplierId): array
    {
        $items = SupplierSettingsStore::getSupplierIngredients($supplierId);
        if ($items === []) {
            return [];
        }

        $ingredients = DB::table('ingredients')
            ->whereIn('id', array_keys($items))
            ->get()
            ->keyBy('id');

        $result = [];
        foreach ($items as $ingId => $meta) {
            $ing = $ingredients->get($ingId);
            if (! $ing) {
                continue;
            }
            $result[] = [
                'ingredient_id' => $ingId,
                'ingredient_code' => $ing->code,
                'ingredient_name' => (string) $ing->name,
                'base_unit' => (string) $ing->unit,
                'supplier_sku' => (string) ($meta['supplier_sku'] ?? ''),
                'purchase_unit' => $meta['purchase_unit'] ?? $ing->purchase_unit,
                'conversion_factor' => $meta['conversion_factor'] ?? $ing->purchase_factor,
                'lead_time_days' => $meta['lead_time_days'] ?? null,
                'min_order_qty' => $meta['min_order_qty'] ?? null,
                'note' => $meta['note'] ?? null,
                'updated_at' => $meta['updated_at'] ?? null,
            ];
        }

        usort($result, fn (array $a, array $b): int => strcmp($a['ingredient_name'], $b['ingredient_name']));

        return $result;
    }

    /**
     * C05.08: Purchase orders and stock documents (receipt / return) for a supplier.
     * Financial cost totals are redacted to null when $includeFinance is false.
     *
     * @return array{purchase_orders: list<array<string, mixed>>, stock_documents: list<array<string, mixed>>}
     */
    public function purchaseHistory(int $supplierId, bool $includeFinance): array
    {
        $poRows = DB::table('purchase_orders as p')
            ->leftJoin('users as u', 'u.id', '=', 'p.user_id')
            ->where('p.supplier_id', $supplierId)
            ->select('p.*', 'u.name as creator_name')
            ->orderByDesc('p.id')
            ->limit(100)
            ->get();

        $poTotals = [];
        $poLineCounts = [];
        if ($poRows->isNotEmpty()) {
            $linesAgg = DB::table('purchase_order_lines')
                ->whereIn('purchase_order_id', $poRows->pluck('id'))
                ->groupBy('purchase_order_id')
                ->selectRaw('purchase_order_id, COUNT(*) as line_count, COALESCE(SUM(total_cost), 0) as total_cost')
                ->get();
            foreach ($linesAgg as $agg) {
                $poLineCounts[(int) $agg->purchase_order_id] = (int) $agg->line_count;
                $poTotals[(int) $agg->purchase_order_id] = (int) $agg->total_cost;
            }
        }

        $purchaseOrders = [];
        foreach ($poRows as $po) {
            $pid = (int) $po->id;
            $purchaseOrders[] = [
                'id' => $pid,
                'status' => (string) $po->status,
                'due_on' => $includeFinance ? $po->due_on : null,
                'note' => $po->note,
                'creator_name' => $po->creator_name ?? 'Hệ thống',
                'line_count' => $poLineCounts[$pid] ?? 0,
                'total_cost' => $includeFinance ? ($poTotals[$pid] ?? 0) : null,
                'created_at' => (string) $po->created_at,
            ];
        }

        $docRows = DB::table('stock_documents as d')
            ->leftJoin('warehouses as w', 'w.id', '=', 'd.warehouse_id')
            ->leftJoin('users as u', 'u.id', '=', 'd.user_id')
            ->where('d.supplier_id', $supplierId)
            ->whereIn('d.kind', ['receipt', 'return'])
            ->select('d.*', 'w.name as warehouse_name', 'u.name as creator_name')
            ->orderByDesc('d.id')
            ->limit(100)
            ->get();

        $docTotals = [];
        $docLineCounts = [];
        if ($docRows->isNotEmpty()) {
            $docAgg = DB::table('stock_document_lines')
                ->whereIn('stock_document_id', $docRows->pluck('id'))
                ->groupBy('stock_document_id')
                ->selectRaw('stock_document_id, COUNT(*) as line_count, COALESCE(SUM(total_cost), 0) as total_cost')
                ->get();
            foreach ($docAgg as $agg) {
                $docLineCounts[(int) $agg->stock_document_id] = (int) $agg->line_count;
                $docTotals[(int) $agg->stock_document_id] = (int) $agg->total_cost;
            }
        }

        $stockDocuments = [];
        foreach ($docRows as $doc) {
            $did = (int) $doc->id;
            $stockDocuments[] = [
                'id' => $did,
                'kind' => (string) $doc->kind,
                'status' => (string) $doc->status,
                'warehouse_name' => $doc->warehouse_name ?? 'Kho chính',
                'purchase_order_id' => $doc->purchase_order_id ? (int) $doc->purchase_order_id : null,
                'reason' => $doc->reason,
                'creator_name' => $doc->creator_name ?? 'Hệ thống',
                'line_count' => $docLineCounts[$did] ?? 0,
                'total_cost' => $includeFinance ? ($docTotals[$did] ?? 0) : null,
                'posted_at' => $doc->posted_at ? (string) $doc->posted_at : null,
                'created_at' => (string) $doc->created_at,
            ];
        }

        return [
            'purchase_orders' => $purchaseOrders,
            'stock_documents' => $stockDocuments,
        ];
    }

    /**
     * C05.10: Attach a private purchasing document on local disk linked to a supplier.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function attachDocument(int $supplierId, array $data, UploadedFile $file): array
    {
        $supplier = DB::table('suppliers')->find($supplierId);
        abort_unless($supplier !== null, 404, 'Không tìm thấy nhà cung cấp.');

        if (! empty($data['purchase_order_id'])) {
            $poExists = DB::table('purchase_orders')
                ->where('id', (int) $data['purchase_order_id'])
                ->where('supplier_id', $supplierId)
                ->exists();
            abort_unless($poExists, 422, 'Đơn mua hàng không thuộc nhà cung cấp này.');
        }

        if (! empty($data['stock_document_id'])) {
            $sdExists = DB::table('stock_documents')
                ->where('id', (int) $data['stock_document_id'])
                ->where('supplier_id', $supplierId)
                ->exists();
            abort_unless($sdExists, 422, 'Phiếu kho không thuộc nhà cung cấp này.');
        }

        $path = $file->store('c05/supplier-documents/'.$supplierId, 'local');
        abort_unless(is_string($path) && $path !== '', 422, 'Không thể lưu tệp chứng từ.');

        $structured = [
            'module' => 'c05',
            'supplier_id' => $supplierId,
            'purchase_order_id' => ! empty($data['purchase_order_id']) ? (int) $data['purchase_order_id'] : null,
            'stock_document_id' => ! empty($data['stock_document_id']) ? (int) $data['stock_document_id'] : null,
            'document_number' => isset($data['document_number']) && trim((string) $data['document_number']) !== '' ? trim((string) $data['document_number']) : null,
            'issued_on' => isset($data['issued_on']) && trim((string) $data['issued_on']) !== '' ? trim((string) $data['issued_on']) : null,
            'original_name' => $file->getClientOriginalName(),
            'size_bytes' => $file->getSize(),
            'note' => isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null,
        ];

        $docId = (int) DB::table('document_records')->insertGetId([
            'kind' => (string) $data['kind'],
            'title' => trim((string) $data['title']),
            'file_path' => $path,
            'mime_type' => $file->getClientMimeType() ?: $file->getMimeType(),
            'status' => 'pending',
            'structured_data' => json_encode($structured, JSON_UNESCAPED_UNICODE),
            'uploaded_by' => Auth::guard('web')->id(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        AuditService::record(
            action: 'supplier.document_attached',
            subjectType: 'supplier',
            subjectId: $supplierId,
            details: [
                'document_id' => $docId,
                'kind' => (string) $data['kind'],
                'title' => trim((string) $data['title']),
                'original_name' => $structured['original_name'],
            ],
        );

        return [
            'id' => $docId,
            'kind' => (string) $data['kind'],
            'title' => trim((string) $data['title']),
            'mime_type' => $file->getClientMimeType() ?: $file->getMimeType(),
            'meta' => $structured,
        ];
    }

    /**
     * C05.10: List attached documents for a supplier.
     *
     * @return list<array<string, mixed>>
     */
    public function documentsForSupplier(int $supplierId): array
    {
        $rows = DB::table('document_records as d')
            ->leftJoin('users as u', 'u.id', '=', 'd.uploaded_by')
            ->whereNotNull('d.structured_data')
            ->select('d.*', 'u.name as uploader_name')
            ->orderByDesc('d.id')
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $meta = json_decode((string) $row->structured_data, true);
            if (! is_array($meta) || (int) ($meta['supplier_id'] ?? 0) !== $supplierId) {
                continue;
            }
            $result[] = [
                'id' => (int) $row->id,
                'kind' => (string) $row->kind,
                'kind_label' => self::DOCUMENT_KINDS[$row->kind] ?? (string) $row->kind,
                'title' => (string) $row->title,
                'mime_type' => (string) ($row->mime_type ?? 'application/octet-stream'),
                'status' => (string) $row->status,
                'uploader_name' => $row->uploader_name ?? 'Hệ thống',
                'meta' => $meta,
                'created_at' => (string) $row->created_at,
            ];
        }

        return $result;
    }

    /**
     * C05.10: Validate and resolve private local file for authorized download.
     *
     * @return array{id: int, file_path: string, download_name: string, mime_type: string, supplier_id: int}
     */
    public function findDocumentForDownload(int $docId): array
    {
        $row = DB::table('document_records')->find($docId);
        abort_unless($row !== null, 404, 'Không tìm thấy chứng từ.');

        $meta = json_decode((string) ($row->structured_data ?? ''), true);
        abort_unless(
            is_array($meta) && ($meta['module'] ?? '') === 'c05' && ! empty($meta['supplier_id']),
            404,
            'Chứng từ không thuộc hồ sơ nhà cung cấp.'
        );

        abort_unless(
            Storage::disk('local')->exists((string) $row->file_path),
            404,
            'Tệp chứng từ không tồn tại trên hệ thống lưu trữ.'
        );

        $downloadName = is_string($meta['original_name'] ?? null) && trim($meta['original_name']) !== ''
            ? basename($meta['original_name'])
            : basename((string) $row->file_path);

        return [
            'id' => (int) $row->id,
            'file_path' => (string) $row->file_path,
            'download_name' => $downloadName,
            'mime_type' => (string) ($row->mime_type ?: 'application/octet-stream'),
            'supplier_id' => (int) $meta['supplier_id'],
        ];
    }

    /**
     * C05.11: Record a supplier quality evaluation (score 1..5, late deliveries, defect count, comment).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function recordEvaluation(int $supplierId, array $data): array
    {
        $supplier = DB::table('suppliers')->find($supplierId);
        abort_unless($supplier !== null, 404, 'Không tìm thấy nhà cung cấp.');

        $score = (int) $data['score'];
        $lateDeliveries = max(0, (int) ($data['late_deliveries'] ?? 0));
        $defectCount = max(0, (int) ($data['defect_count'] ?? 0));
        $comment = isset($data['comment']) && trim((string) $data['comment']) !== '' ? trim((string) $data['comment']) : null;
        $actorId = Auth::guard('web')->id();

        $insert = [
            'supplier_id' => $supplierId,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        $scoreCol = SupplierSettingsStore::firstColumn('supplier_evaluations', ['score', 'rating']);
        if ($scoreCol) {
            $insert[$scoreCol] = $score;
        }
        $lateCol = SupplierSettingsStore::firstColumn('supplier_evaluations', ['late_deliveries', 'late_count', 'delivery_delays']);
        if ($lateCol) {
            $insert[$lateCol] = $lateDeliveries;
        }
        $defectCol = SupplierSettingsStore::firstColumn('supplier_evaluations', ['defect_count', 'defects', 'quality_issues', 'error_count']);
        if ($defectCol) {
            $insert[$defectCol] = $defectCount;
        }
        $commentCol = SupplierSettingsStore::firstColumn('supplier_evaluations', ['comment', 'note', 'remarks', 'review']);
        if ($commentCol) {
            $insert[$commentCol] = $comment;
        }
        $actorCol = SupplierSettingsStore::firstColumn('supplier_evaluations', ['evaluated_by', 'user_id', 'created_by']);
        if ($actorCol) {
            $insert[$actorCol] = $actorId;
        }
        $dateCol = SupplierSettingsStore::firstColumn('supplier_evaluations', ['evaluated_at', 'evaluated_on']);
        if ($dateCol) {
            $insert[$dateCol] = $dateCol === 'evaluated_on' ? now()->toDateString() : now();
        }

        $evalId = (int) DB::table('supplier_evaluations')->insertGetId($insert);

        AuditService::record(
            action: 'supplier.evaluated',
            subjectType: 'supplier',
            subjectId: $supplierId,
            details: [
                'evaluation_id' => $evalId,
                'score' => $score,
                'late_deliveries' => $lateDeliveries,
                'defect_count' => $defectCount,
                'comment' => $comment,
            ],
            actorId: $actorId,
        );

        return [
            'id' => $evalId,
            'supplier_id' => $supplierId,
            'score' => $score,
            'late_deliveries' => $lateDeliveries,
            'defect_count' => $defectCount,
            'comment' => $comment,
        ];
    }

    /**
     * C05.11: List evaluations and aggregate metrics for a supplier using bcmath.
     *
     * @return array{
     *   items: list<array<string, mixed>>,
     *   summary: array{count: int, avg_score: string|null, total_late_deliveries: int, total_defects: int}
     * }
     */
    public function evaluationsForSupplier(int $supplierId): array
    {
        if (SupplierSettingsStore::columns('supplier_evaluations') === []) {
            return [
                'items' => [],
                'summary' => ['count' => 0, 'avg_score' => null, 'total_late_deliveries' => 0, 'total_defects' => 0],
            ];
        }

        $actorCol = SupplierSettingsStore::firstColumn('supplier_evaluations', ['evaluated_by', 'user_id', 'created_by']);
        $scoreCol = SupplierSettingsStore::firstColumn('supplier_evaluations', ['score', 'rating']);
        $lateCol = SupplierSettingsStore::firstColumn('supplier_evaluations', ['late_deliveries', 'late_count', 'delivery_delays']);
        $defectCol = SupplierSettingsStore::firstColumn('supplier_evaluations', ['defect_count', 'defects', 'quality_issues', 'error_count']);
        $commentCol = SupplierSettingsStore::firstColumn('supplier_evaluations', ['comment', 'note', 'remarks', 'review']);
        $dateCol = SupplierSettingsStore::firstColumn('supplier_evaluations', ['evaluated_at', 'evaluated_on']);

        $query = DB::table('supplier_evaluations as e')->where('e.supplier_id', $supplierId);
        if ($actorCol) {
            $query->leftJoin('users as u', 'u.id', '=', 'e.'.$actorCol)
                ->select('e.*', 'u.name as evaluator_name');
        } else {
            $query->select('e.*');
        }

        $rows = $query->orderByDesc('e.id')->limit(100)->get();

        $items = [];
        $scoreSum = 0;
        $totalLate = 0;
        $totalDefects = 0;

        foreach ($rows as $row) {
            $score = $scoreCol ? (int) ($row->{$scoreCol} ?? 0) : 0;
            $late = $lateCol ? (int) ($row->{$lateCol} ?? 0) : 0;
            $defects = $defectCol ? (int) ($row->{$defectCol} ?? 0) : 0;
            $comment = $commentCol ? $row->{$commentCol} : null;
            $evaluatedAt = $dateCol && ! empty($row->{$dateCol}) ? (string) $row->{$dateCol} : (string) $row->created_at;

            $scoreSum += $score;
            $totalLate += $late;
            $totalDefects += $defects;

            $items[] = [
                'id' => (int) $row->id,
                'score' => $score,
                'late_deliveries' => $late,
                'defect_count' => $defects,
                'comment' => $comment,
                'evaluator_name' => $row->evaluator_name ?? 'Hệ thống',
                'evaluated_at' => $evaluatedAt,
            ];
        }

        $count = count($items);
        $avgScore = $count > 0 ? bcdiv((string) $scoreSum, (string) $count, 2) : null;

        return [
            'items' => $items,
            'summary' => [
                'count' => $count,
                'avg_score' => $avgScore,
                'total_late_deliveries' => $totalLate,
                'total_defects' => $totalDefects,
            ],
        ];
    }

    /**
     * @return array{count: int, avg_score: string|null, total_late_deliveries: int, total_defects: int}
     */
    public function evaluationSummary(int $supplierId): array
    {
        return $this->evaluationsForSupplier($supplierId)['summary'];
    }
}
