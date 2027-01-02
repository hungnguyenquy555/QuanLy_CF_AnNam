<?php

namespace App\Domains\Management\Services\D08_ExpenseIncome;

use App\Domains\Pos\Services\B06_CashShift\DrawerCash;
use App\Domains\Pos\Services\B06_CashShift\DrawerExpenseSlip;
use App\Domains\Shared\AuditService;
use App\Domains\Shared\DocumentSequenceService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\MoneyService;
use App\Domains\Shared\RbacService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Nghiệp vụ Phiếu thu/chi, Phê duyệt theo hạn mức, Đảo chứng từ bất biến, Định kỳ & Chứng từ (D08.03..D08.22).
 */
final class VoucherService
{
    /**
     * Hạn mức tối đa Quản lý (manager) được phép tự ghi sổ phiếu (2.000.000 ₫).
     * Vượt mức này bắt buộc chuyển pending_approval và do Chủ quán hoặc Kế toán duyệt (D08.19).
     */
    public const MANAGER_APPROVAL_LIMIT = 2_000_000;

    public const FUNDS = [
        'cash' => 'Quỹ tiền mặt',
        'bank' => 'Tài khoản ngân hàng',
    ];

    public const STATUSES = [
        'draft' => 'Phiếu nháp',
        'pending_approval' => 'Chờ duyệt',
        'posted' => 'Đã ghi sổ',
        'rejected' => 'Từ chối',
    ];

    public const SHIPPING_SCOPES = [
        'operations' => 'Chi phí vận hành',
        'customer_delivery' => 'Chi phí giao khách',
        'purchase' => 'Chi phí vận chuyển mua hàng (Nhập kho)',
    ];

    public const FREQUENCIES = [
        'daily' => 'Hàng ngày',
        'weekly' => 'Hàng tuần',
        'monthly' => 'Hàng tháng',
        'quarterly' => 'Hàng quý',
        'yearly' => 'Hàng năm',
    ];

    public const DOC_KINDS = [
        'invoice' => 'Hóa đơn',
        'receipt' => 'Biên lai / Phiếu thu chi',
        'other' => 'Chứng từ khác',
    ];

    public function __construct(
        private readonly FinanceCategoryService $categories,
    ) {}

    public function canFullManage(?object $user = null): bool
    {
        return RbacService::hasAnyRole(['owner'], $user)
            || RbacService::allowed('finance.manage', $user);
    }

    public function canPostVoucher(object $voucher, ?object $user = null, ?string $resolvedNature = null): bool
    {
        if ($this->canFullManage($user)) {
            return true;
        }

        if (! RbacService::hasAnyRole(['manager'], $user)) {
            return false;
        }

        $nature = $resolvedNature ?? $this->categories->resolveNature((string) $voucher->category_code, (string) $voucher->direction);
        if ($this->categories->isCapitalNature($nature)) {
            return false;
        }

        return (int) $voucher->amount <= self::MANAGER_APPROVAL_LIMIT;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function listVouchers(array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $filtered = $this->listAllFilteredVouchers($filters);
        $page = max(1, (int) ($filters['page'] ?? request()->input('page', 1)));
        $items = $filtered->slice(($page - 1) * $perPage, $perPage)->values();

        return new \Illuminate\Pagination\LengthAwarePaginator(
            $items,
            $filtered->count(),
            $perPage,
            $page,
            [
                'path' => request()->url(),
                'query' => request()->query(),
            ]
        );
    }

    /**
     * Tra cứu & lọc lịch sử thu chi (D08.21, D08.22).
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, object>
     */
    public function listAllFilteredVouchers(array $filters = []): Collection
    {
        $q = trim((string) ($filters['q'] ?? ''));
        $direction = (string) ($filters['direction'] ?? '');
        $categoryCode = trim((string) ($filters['category_code'] ?? ''));
        $fund = (string) ($filters['fund'] ?? '');
        $status = (string) ($filters['status'] ?? '');
        $createdBy = $filters['created_by'] ?? null;
        $dateField = (string) ($filters['date_field'] ?? 'occurred_at');
        $fromDate = trim((string) ($filters['from_date'] ?? ''));
        $toDate = trim((string) ($filters['to_date'] ?? ''));

        $rows = DB::table('finance_vouchers as v')
            ->leftJoin('users as u', 'u.id', '=', 'v.user_id')
            ->select([
                'v.*',
                'u.name as creator_name',
                'u.role as creator_role',
            ])
            ->when($direction !== '', fn ($query) => $query->where('v.direction', $direction))
            ->when($categoryCode !== '', fn ($query) => $query->whereRaw('LOWER(v.category_code) = ?', [strtolower($categoryCode)]))
            ->when($fund !== '', fn ($query) => $query->where('v.fund', $fund))
            ->when($status !== '', fn ($query) => $query->where('v.status', $status))
            ->when(! empty($createdBy), fn ($query) => $query->where('v.user_id', (int) $createdBy))
            ->orderByDesc('v.id')
            ->get();

        $enriched = $this->hydrateVouchers($rows);

        return $enriched->filter(function (object $voucher) use ($q, $dateField, $fromDate, $toDate): bool {
            if ($q !== '') {
                $needle = mb_strtolower($q);
                $haystack = mb_strtolower(implode(' ', [
                    (string) $voucher->voucher_code,
                    (string) $voucher->source_key,
                    (string) $voucher->category_code,
                    (string) $voucher->category_name,
                    (string) $voucher->description,
                    (string) ($voucher->counterparty ?? ''),
                    (string) ($voucher->creator_name ?? ''),
                    (string) ($voucher->invoice_no ?? ''),
                    (string) ($voucher->campaign_code ?? ''),
                    (string) ($voucher->equipment_name ?? ''),
                ]));
                if (! str_contains($haystack, $needle)) {
                    return false;
                }
            }

            $compareDate = $dateField === 'paid_at'
                ? ($voucher->paid_date ?? '')
                : ($voucher->occurred_date ?? '');

            if ($fromDate !== '' && ($compareDate === '' || $compareDate < $fromDate)) {
                return false;
            }
            if ($toDate !== '' && ($compareDate === '' || $compareDate > $toDate)) {
                return false;
            }

            return true;
        })->values();
    }

    public function findVoucherOrFail(int $id): object
    {
        $row = DB::table('finance_vouchers as v')
            ->leftJoin('users as u', 'u.id', '=', 'v.user_id')
            ->select([
                'v.*',
                'u.name as creator_name',
                'u.role as creator_role',
            ])
            ->where('v.id', $id)
            ->first();

        abort_unless($row !== null, 404, 'Không tìm thấy phiếu thu chi.');

        $hydrated = $this->hydrateVouchers(collect([$row]))->first();
        $hydrated->attachments = $this->listAttachments($id);

        return $hydrated;
    }

    /**
     * Tạo phiếu thu / chi mới (D08.03, D08.04, D08.19).
     *
     * @param  array<string, mixed>  $data
     */
    public function createVoucher(array $data, ?UploadedFile $attachment, object $actor, ?string $idempotencyKey = null): object
    {
        $direction = (string) $data['direction'];
        $categoryCode = strtoupper(trim((string) $data['category_code']));
        $amount = (int) $data['amount'];
        $fund = (string) $data['fund'];
        $description = trim((string) $data['description']);
        $action = (string) ($data['action'] ?? 'draft');
        $occurredAt = ! empty($data['occurred_at'])
            ? CarbonImmutable::parse((string) $data['occurred_at'])->toDateString()
            : now()->toDateString();

        abort_unless(in_array($direction, ['in', 'out'], true), 422, 'Hướng phiếu thu/chi không hợp lệ.');
        abort_unless(in_array($fund, array_keys(self::FUNDS), true), 422, 'Quỹ tiền không hợp lệ.');
        abort_if($amount <= 0, 422, 'Số tiền phải là số nguyên dương lớn hơn 0.');
        abort_if($description === '', 422, 'Vui lòng nhập nội dung thu chi.');

        $category = $this->assertCategoryAllowed($categoryCode, $direction);
        $nature = (string) $category->nature;

        if ($action === 'post') {
            $stub = (object) ['direction' => $direction, 'category_code' => $category->code, 'amount' => $amount];
            abort_unless(
                $this->canPostVoucher($stub, $actor, $nature),
                403,
                'Khoản này vượt hạn mức 2.000.000 ₫ của Quản lý hoặc thuộc nhóm góp/rút vốn, cần Chủ quán hoặc Kế toán duyệt.'
            );
        }

        $branchId = RbacService::defaultBranchId();
        $metaInput = $this->extractMetaFromInput($data, $occurredAt, $branchId);
        $canonicalPayload = [
            'direction' => $direction,
            'category_code' => (string) $category->code,
            'amount' => $amount,
            'fund' => $fund,
            'description' => $description,
            'action' => $action,
            'meta' => $metaInput,
        ];

        $execute = function () use ($direction, $category, $nature, $amount, $fund, $description, $action, $occurredAt, $branchId, $metaInput, $actor): array {
            $prefix = $direction === 'in' ? 'PT' : 'PC';
            $period = str_replace('-', '', $occurredAt);
            $voucherCode = DocumentSequenceService::next($prefix, $branchId, $period, 5);
            $sourceKey = 'd08:'.$voucherCode;

            $targetStatus = match ($action) {
                'submit' => 'pending_approval',
                'post' => 'posted',
                'auto' => $this->canPostVoucher((object) ['direction' => $direction, 'category_code' => $category->code, 'amount' => $amount], $actor, $nature)
                    ? 'posted'
                    : 'pending_approval',
                default => 'draft',
            };

            $now = now();
            $voucherId = (int) DB::table('finance_vouchers')->insertGetId([
                'direction' => $direction,
                'category_code' => (string) $category->code,
                'amount' => $amount,
                'fund' => $fund,
                'description' => mb_substr($description, 0, 255),
                'source_key' => $sourceKey,
                'status' => $targetStatus,
                'user_id' => (int) $actor->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $meta = array_merge($metaInput, [
                'voucher_code' => $voucherCode,
                'nature' => $nature,
                'branch_id' => $branchId,
            ]);

            if ($targetStatus === 'posted') {
                $this->writeCashBookOnce(
                    occurredAt: $occurredAt.' '.now()->format('H:i:s'),
                    fund: $fund,
                    direction: $direction,
                    amount: $amount,
                    categoryCode: (string) $category->code,
                    description: $description,
                    voucherSourceKey: $sourceKey,
                    actorId: (int) $actor->id,
                );
                $meta['approved_by'] = (int) $actor->id;
                $meta['approved_at'] = $now->toIso8601String();
                $meta['paid_at'] = $occurredAt;
            }

            $this->saveVoucherMeta($voucherId, $voucherCode, $meta, (int) $actor->id);
            if ($targetStatus === 'posted') {
                $this->moveDrawer($voucherId, $direction, $fund, $amount, $occurredAt, $actor);
            }

            AuditService::record(
                action: $targetStatus === 'posted' ? 'd08.voucher_posted' : 'd08.voucher_created',
                subjectType: 'finance_voucher',
                subjectId: $voucherId,
                details: [
                    'voucher_code' => $voucherCode,
                    'direction' => $direction,
                    'category_code' => (string) $category->code,
                    'nature' => $nature,
                    'amount' => $amount,
                    'fund' => $fund,
                    'status' => $targetStatus,
                ],
                after: [
                    'id' => $voucherId,
                    'status' => $targetStatus,
                    'amount' => $amount,
                ],
                branchId: $branchId,
                actorId: (int) $actor->id,
            );

            return [
                'resource_type' => 'finance_voucher',
                'resource_id' => $voucherId,
                'status_code' => 201,
            ];
        };

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $res = IdempotencyService::run(
                scope: 'd08.voucher.create',
                key: $idempotencyKey,
                payload: $canonicalPayload,
                callback: $execute,
                actorId: (int) $actor->id,
            );
            $voucherId = (int) $res['resource_id'];
            if ($attachment !== null && ! ($res['_replayed'] ?? false)) {
                $this->attachDocument($voucherId, $attachment, ['doc_kind' => $data['doc_kind'] ?? 'invoice'], $actor);
            }

            return $this->findVoucherOrFail($voucherId);
        }

        $res = DB::transaction($execute, 3);
        $voucherId = (int) $res['resource_id'];
        if ($attachment !== null) {
            $this->attachDocument($voucherId, $attachment, ['doc_kind' => $data['doc_kind'] ?? 'invoice'], $actor);
        }

        return $this->findVoucherOrFail($voucherId);
    }

    /**
     * Cập nhật phiếu ở trạng thái nháp / chờ duyệt (chặn 409 nếu đã post - D08.20).
     *
     * @param  array<string, mixed>  $data
     */
    public function updateVoucher(int $id, array $data, ?UploadedFile $attachment, object $actor): object
    {
        $updated = DB::transaction(function () use ($id, $data, $actor): object {
            $existing = DB::table('finance_vouchers')->where('id', $id)->lockForUpdate()->first();
            abort_unless($existing !== null, 404, 'Không tìm thấy phiếu thu chi.');
            abort_if(
                $existing->status === 'posted',
                409,
                'Phiếu đã ghi sổ là bất biến, không thể chỉnh sửa trực tiếp. Vui lòng tạo chứng từ đảo hoặc điều chỉnh.'
            );
            abort_if(
                $existing->status === 'rejected',
                409,
                'Phiếu đã bị từ chối, không thể chỉnh sửa.'
            );

            $direction = array_key_exists('direction', $data) ? (string) $data['direction'] : (string) $existing->direction;
            $categoryCode = array_key_exists('category_code', $data)
                ? strtoupper(trim((string) $data['category_code']))
                : (string) $existing->category_code;
            $amount = array_key_exists('amount', $data) ? (int) $data['amount'] : (int) $existing->amount;
            $fund = array_key_exists('fund', $data) ? (string) $data['fund'] : (string) $existing->fund;
            $description = array_key_exists('description', $data) ? trim((string) $data['description']) : (string) $existing->description;

            abort_if($amount <= 0, 422, 'Số tiền phải là số nguyên dương lớn hơn 0.');
            abort_if($description === '', 422, 'Vui lòng nhập nội dung thu chi.');
            abort_unless(in_array($fund, array_keys(self::FUNDS), true), 422, 'Quỹ tiền không hợp lệ.');

            $category = $this->assertCategoryAllowed($categoryCode, $direction);
            $metaMap = $this->loadVoucherMetaMap([$id]);
            $oldMeta = $metaMap[$id] ?? [];
            $occurredAt = ! empty($data['occurred_at'])
                ? CarbonImmutable::parse((string) $data['occurred_at'])->toDateString()
                : ($oldMeta['occurred_at'] ?? substr((string) $existing->created_at, 0, 10));

            $newMeta = array_merge($oldMeta, $this->extractMetaFromInput($data, $occurredAt, (int) ($oldMeta['branch_id'] ?? RbacService::defaultBranchId())));
            $newMeta['nature'] = (string) $category->nature;
            $voucherCode = (string) ($newMeta['voucher_code'] ?? ('V-'.$id));

            $beforeScalar = [
                'direction' => (string) $existing->direction,
                'category_code' => (string) $existing->category_code,
                'amount' => (int) $existing->amount,
                'fund' => (string) $existing->fund,
                'description' => (string) $existing->description,
                'occurred_at' => (string) ($oldMeta['occurred_at'] ?? ''),
            ];
            $afterScalar = [
                'direction' => $direction,
                'category_code' => (string) $category->code,
                'amount' => $amount,
                'fund' => $fund,
                'description' => mb_substr($description, 0, 255),
                'occurred_at' => $occurredAt,
            ];

            DB::table('finance_vouchers')->where('id', $id)->update([
                'direction' => $direction,
                'category_code' => (string) $category->code,
                'amount' => $amount,
                'fund' => $fund,
                'description' => mb_substr($description, 0, 255),
                'updated_at' => now(),
            ]);

            $this->saveVoucherMeta($id, $voucherCode, $newMeta, (int) $actor->id);

            AuditService::record(
                action: 'd08.voucher_updated',
                subjectType: 'finance_voucher',
                subjectId: $id,
                details: ['changes' => AuditService::diff($beforeScalar, $afterScalar)],
                before: $beforeScalar,
                after: $afterScalar,
                branchId: RbacService::defaultBranchId(),
                actorId: (int) $actor->id,
            );

            return $existing;
        }, 3);

        if ($attachment !== null && $updated) {
            $this->attachDocument($id, $attachment, ['doc_kind' => $data['doc_kind'] ?? 'invoice'], $actor);
        }

        return $this->findVoucherOrFail($id);
    }

    /**
     * Chặn xóa cứng phiếu đã ghi sổ (`409`); chỉ cho phép hủy/xóa phiếu nháp chưa phát sinh sổ quỹ (D08.20).
     */
    public function deleteVoucher(int $id, object $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            $existing = DB::table('finance_vouchers')->where('id', $id)->lockForUpdate()->first();
            abort_unless($existing !== null, 404, 'Không tìm thấy phiếu thu chi.');

            abort_if(
                $existing->status === 'posted',
                409,
                'Phiếu đã ghi sổ là bất biến, không được phép xóa. Hãy lập chứng từ đảo/bù để điều chỉnh.'
            );
            abort_if(
                $existing->status === 'pending_approval',
                409,
                'Phiếu đang chờ phê duyệt, vui lòng từ chối thay vì xóa.'
            );

            $attachments = $this->listAttachments($id);
            DB::table('finance_vouchers')->where('id', $id)->delete();

            AuditService::record(
                action: 'd08.voucher_deleted',
                subjectType: 'finance_voucher',
                subjectId: $id,
                details: [
                    'source_key' => $existing->source_key,
                    'amount' => (int) $existing->amount,
                    'status' => $existing->status,
                    'attachment_count' => $attachments->count(),
                ],
                branchId: RbacService::defaultBranchId(),
                actorId: (int) $actor->id,
            );
        }, 3);
    }

    public function submitVoucher(int $id, object $actor): object
    {
        DB::transaction(function () use ($id, $actor): void {
            $voucher = DB::table('finance_vouchers')->where('id', $id)->lockForUpdate()->first();
            abort_unless($voucher !== null, 404, 'Không tìm thấy phiếu thu chi.');

            if ($voucher->status === 'pending_approval') {
                return;
            }
            abort_unless($voucher->status === 'draft', 409, 'Chỉ phiếu nháp mới có thể gửi duyệt.');

            DB::table('finance_vouchers')->where('id', $id)->update([
                'status' => 'pending_approval',
                'updated_at' => now(),
            ]);

            AuditService::record(
                action: 'd08.voucher_submitted',
                subjectType: 'finance_voucher',
                subjectId: $id,
                details: ['source_key' => $voucher->source_key, 'amount' => (int) $voucher->amount],
                branchId: RbacService::defaultBranchId(),
                actorId: (int) $actor->id,
            );
        }, 3);

        return $this->findVoucherOrFail($id);
    }

    /**
     * Phê duyệt & ghi sổ phiếu thu/chi (D08.03, D08.04, D08.19).
     * Cập nhật dòng hiện có từ draft/pending_approval -> posted và ghi đúng 1 dòng sổ quỹ.
     */
    public function postVoucher(int $id, object $actor, ?string $idempotencyKey = null): object
    {
        $execute = function () use ($id, $actor): array {
            $voucher = DB::table('finance_vouchers')->where('id', $id)->lockForUpdate()->first();
            abort_unless($voucher !== null, 404, 'Không tìm thấy phiếu thu chi.');

            abort_if(
                $this->categories->isReservedSalesCategory((string) $voucher->category_code),
                422,
                'Không thể ghi sổ phiếu thu doanh thu bán hàng thủ công (trùng nguồn POS).'
            );

            $nature = $this->categories->resolveNature((string) $voucher->category_code, (string) $voucher->direction);
            abort_unless(
                $this->canPostVoucher($voucher, $actor, $nature),
                403,
                'Khoản thu/chi vượt hạn mức 2.000.000 ₫ của Quản lý hoặc thuộc nhóm góp/rút vốn, cần Chủ quán hoặc Kế toán phê duyệt.'
            );

            $metaMap = $this->loadVoucherMetaMap([$id]);
            $meta = $metaMap[$id] ?? [];

            if ($voucher->status === 'posted') {
                $this->writeCashBookOnce(
                    occurredAt: ($meta['occurred_at'] ?? substr((string) $voucher->created_at, 0, 10)).' '.now()->format('H:i:s'),
                    fund: (string) $voucher->fund,
                    direction: (string) $voucher->direction,
                    amount: (int) $voucher->amount,
                    categoryCode: (string) $voucher->category_code,
                    description: (string) $voucher->description,
                    voucherSourceKey: (string) $voucher->source_key,
                    actorId: (int) ($voucher->user_id ?? $actor->id),
                );

                return [
                    'resource_type' => 'finance_voucher',
                    'resource_id' => $id,
                    'status_code' => 200,
                ];
            }

            abort_unless(
                in_array($voucher->status, ['draft', 'pending_approval'], true),
                409,
                'Phiếu đã bị từ chối hoặc ở trạng thái không thể ghi sổ.'
            );

            $now = now();
            DB::table('finance_vouchers')->where('id', $id)->update([
                'status' => 'posted',
                'updated_at' => $now,
            ]);

            $occurredDate = $meta['occurred_at'] ?? substr((string) $voucher->created_at, 0, 10);
            $this->writeCashBookOnce(
                occurredAt: $occurredDate.' '.$now->format('H:i:s'),
                fund: (string) $voucher->fund,
                direction: (string) $voucher->direction,
                amount: (int) $voucher->amount,
                categoryCode: (string) $voucher->category_code,
                description: (string) $voucher->description,
                voucherSourceKey: (string) $voucher->source_key,
                actorId: (int) $actor->id,
            );

            $voucherCode = (string) ($meta['voucher_code'] ?? ('V-'.$id));
            $meta['approved_by'] = (int) $actor->id;
            $meta['approved_at'] = $now->toIso8601String();
            $meta['paid_at'] = $occurredDate;
            $meta['nature'] = $nature;
            $this->saveVoucherMeta($id, $voucherCode, $meta, (int) $actor->id);
            $this->moveDrawer($id, (string) $voucher->direction, (string) $voucher->fund, (int) $voucher->amount, $occurredDate, $actor);

            AuditService::record(
                action: 'd08.voucher_posted',
                subjectType: 'finance_voucher',
                subjectId: $id,
                details: [
                    'voucher_code' => $voucherCode,
                    'source_key' => $voucher->source_key,
                    'direction' => $voucher->direction,
                    'category_code' => $voucher->category_code,
                    'nature' => $nature,
                    'amount' => (int) $voucher->amount,
                    'fund' => $voucher->fund,
                ],
                before: ['status' => $voucher->status],
                after: ['status' => 'posted', 'approved_by' => (int) $actor->id],
                branchId: RbacService::defaultBranchId(),
                actorId: (int) $actor->id,
            );

            return [
                'resource_type' => 'finance_voucher',
                'resource_id' => $id,
                'status_code' => 200,
            ];
        };

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            IdempotencyService::run(
                scope: 'd08.voucher.post.'.$id,
                key: $idempotencyKey,
                payload: ['voucher_id' => $id],
                callback: $execute,
                actorId: (int) $actor->id,
            );

            return $this->findVoucherOrFail($id);
        }

        DB::transaction($execute, 3);

        return $this->findVoucherOrFail($id);
    }

    public function rejectVoucher(int $id, string $reason, object $actor): object
    {
        abort_unless($this->canFullManage($actor), 403, 'Chỉ Chủ quán hoặc Kế toán mới có quyền từ chối phiếu thu chi.');
        $cleanReason = trim($reason);
        abort_if($cleanReason === '', 422, 'Vui lòng nhập lý do từ chối phiếu.');

        DB::transaction(function () use ($id, $cleanReason, $actor): void {
            $voucher = DB::table('finance_vouchers')->where('id', $id)->lockForUpdate()->first();
            abort_unless($voucher !== null, 404, 'Không tìm thấy phiếu thu chi.');
            abort_if($voucher->status === 'posted', 409, 'Phiếu đã ghi sổ không thể từ chối; hãy tạo phiếu đảo.');
            abort_unless(in_array($voucher->status, ['draft', 'pending_approval'], true), 409, 'Phiếu đã bị từ chối trước đó.');

            DB::table('finance_vouchers')->where('id', $id)->update([
                'status' => 'rejected',
                'updated_at' => now(),
            ]);

            $meta = $this->loadVoucherMetaMap([$id])[$id] ?? [];
            $voucherCode = (string) ($meta['voucher_code'] ?? ('V-'.$id));
            $meta['rejected_by'] = (int) $actor->id;
            $meta['rejected_at'] = now()->toIso8601String();
            $meta['reject_reason'] = $cleanReason;
            $this->saveVoucherMeta($id, $voucherCode, $meta, (int) $actor->id);

            AuditService::record(
                action: 'd08.voucher_rejected',
                subjectType: 'finance_voucher',
                subjectId: $id,
                details: ['source_key' => $voucher->source_key],
                before: ['status' => $voucher->status],
                after: ['status' => 'rejected'],
                reason: $cleanReason,
                branchId: RbacService::defaultBranchId(),
                actorId: (int) $actor->id,
            );
        }, 3);

        return $this->findVoucherOrFail($id);
    }

    /**
     * D08.20: Lập chứng từ đảo hoặc bù cho phiếu đã ghi sổ (không sửa/xóa phiếu gốc).
     *
     * @param  array<string, mixed>  $data
     */
    public function reverseVoucher(int $id, array $data, object $actor, ?string $idempotencyKey = null): object
    {
        abort_unless($this->canFullManage($actor), 403, 'Chỉ Chủ quán hoặc Kế toán mới có quyền lập chứng từ đảo/điều chỉnh.');
        abort_if(DrawerExpenseSlip::belongsToOpenShift((string) DB::table('finance_vouchers')->where('id', $id)->value('source_key')), 409,
            'Khoản chi này lấy từ két của ca đang mở. Hãy bấm Hủy ở trang Ca & két tiền để tiền trong két cũng được sửa.');

        return $this->reverseForModule($id, ['through_drawer' => true] + $data, $actor, $idempotencyKey);
    }

    /**
     * Lập chứng từ đảo cho phân hệ khác; phân hệ gọi phải tự kiểm tra quyền trước.
     *
     * @param  array<string, mixed>  $data
     */
    public function reverseForModule(int $id, array $data, object $actor, ?string $idempotencyKey = null): object
    {
        $mode = (string) ($data['mode'] ?? 'reverse');
        $reason = trim((string) ($data['reason'] ?? ''));
        abort_if($reason === '', 422, 'Vui lòng nhập lý do đảo/điều chỉnh chứng từ.');
        abort_unless(in_array($mode, ['reverse', 'adjust'], true), 422, 'Hình thức điều chỉnh không hợp lệ.');

        $payload = [
            'original_id' => $id,
            'mode' => $mode,
            'reason' => $reason,
            'adjust_amount' => isset($data['amount']) ? (int) $data['amount'] : null,
            'adjust_direction' => $data['direction'] ?? null,
        ];

        $execute = function () use ($id, $mode, $reason, $data, $actor): array {
            $orig = DB::table('finance_vouchers')->where('id', $id)->lockForUpdate()->first();
            abort_unless($orig !== null, 404, 'Không tìm thấy phiếu gốc.');
            abort_unless($orig->status === 'posted', 409, 'Chỉ có thể đảo hoặc điều chỉnh phiếu đã ghi sổ.');

            $origMeta = $this->loadVoucherMetaMap([$id])[$id] ?? [];
            if ($mode === 'reverse' && ! empty($origMeta['reversed_by_id'])) {
                abort(409, 'Phiếu này đã có chứng từ đảo trước đó.');
            }

            if ($mode === 'reverse') {
                $newDirection = $orig->direction === 'in' ? 'out' : 'in';
                $newAmount = (int) $orig->amount;
                $newFund = (string) $orig->fund;
            } else {
                $newDirection = (string) ($data['direction'] ?? $orig->direction);
                $newAmount = (int) ($data['amount'] ?? 0);
                $newFund = (string) ($data['fund'] ?? $orig->fund);
                abort_unless(in_array($newDirection, ['in', 'out'], true), 422, 'Hướng phiếu điều chỉnh không hợp lệ.');
                abort_unless(in_array($newFund, array_keys(self::FUNDS), true), 422, 'Quỹ tiền không hợp lệ.');
                abort_if($newAmount <= 0, 422, 'Số tiền điều chỉnh phải lớn hơn 0.');
            }

            $branchId = (int) ($origMeta['branch_id'] ?? RbacService::defaultBranchId());
            $occurredAt = ! empty($data['occurred_at'])
                ? CarbonImmutable::parse((string) $data['occurred_at'])->toDateString()
                : now()->toDateString();

            $origCode = (string) ($origMeta['voucher_code'] ?? ('V-'.$orig->id));
            $prefix = $mode === 'reverse' ? 'DV' : 'DC';
            $revCode = DocumentSequenceService::next($prefix, $branchId, str_replace('-', '', $occurredAt), 5);
            $sourceKey = 'd08:'.$revCode;
            $desc = ($mode === 'reverse' ? 'Đảo phiếu ' : 'Điều chỉnh phiếu ').$origCode.': '.$reason;
            $nature = $this->categories->resolveNature((string) $orig->category_code, (string) $orig->direction);

            $now = now();
            $revId = (int) DB::table('finance_vouchers')->insertGetId([
                'direction' => $newDirection,
                'category_code' => (string) $orig->category_code,
                'amount' => $newAmount,
                'fund' => $newFund,
                'description' => mb_substr($desc, 0, 255),
                'source_key' => $sourceKey,
                'status' => 'posted',
                'user_id' => (int) $actor->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->writeCashBookOnce(
                occurredAt: $occurredAt.' '.$now->format('H:i:s'),
                fund: $newFund,
                direction: $newDirection,
                amount: $newAmount,
                categoryCode: (string) $orig->category_code,
                description: $desc,
                voucherSourceKey: $sourceKey,
                actorId: (int) $actor->id,
            );

            $revMeta = [
                'voucher_code' => $revCode,
                'nature' => $nature,
                'original_nature' => $nature,
                'original_direction' => (string) $orig->direction,
                'reversal_of_id' => $orig->id,
                'reversal_of_code' => $origCode,
                'reversal_mode' => $mode,
                'occurred_at' => $occurredAt,
                'paid_at' => $occurredAt,
                'counterparty' => $origMeta['counterparty'] ?? null,
                'shipping_scope' => $origMeta['shipping_scope'] ?? null,
                'reason' => $reason,
                'approved_by' => (int) $actor->id,
                'approved_at' => $now->toIso8601String(),
                'branch_id' => $branchId,
            ];
            $this->saveVoucherMeta($revId, $revCode, $revMeta, (int) $actor->id);
            if (! empty($data['through_drawer']) && DrawerCash::passed($origCode)) {
                $this->moveDrawer($revId, $newDirection, $newFund, $newAmount, null, $actor);
            }

            if ($mode === 'reverse') {
                $origMeta['reversed_by_id'] = $revId;
                $origMeta['reversed_by_code'] = $revCode;
            } else {
                $adjIds = is_array($origMeta['adjusted_by_ids'] ?? null) ? $origMeta['adjusted_by_ids'] : [];
                $adjIds[] = $revId;
                $origMeta['adjusted_by_ids'] = $adjIds;
            }
            $this->saveVoucherMeta($orig->id, $origCode, $origMeta, (int) $actor->id);

            AuditService::record(
                action: 'd08.voucher_reversed',
                subjectType: 'finance_voucher',
                subjectId: $revId,
                details: [
                    'reversal_of_id' => $orig->id,
                    'reversal_of_code' => $origCode,
                    'reversal_code' => $revCode,
                    'mode' => $mode,
                    'direction' => $newDirection,
                    'amount' => $newAmount,
                    'fund' => $newFund,
                ],
                reason: $reason,
                branchId: $branchId,
                actorId: (int) $actor->id,
            );

            return [
                'resource_type' => 'finance_voucher',
                'resource_id' => $revId,
                'status_code' => 201,
            ];
        };

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $res = IdempotencyService::run(
                scope: 'd08.voucher.reverse.'.$id,
                key: $idempotencyKey,
                payload: $payload,
                callback: $execute,
                actorId: (int) $actor->id,
            );

            return $this->findVoucherOrFail((int) $res['resource_id']);
        }

        $res = DB::transaction($execute, 3);

        return $this->findVoucherOrFail((int) $res['resource_id']);
    }

    /**
     * Phiếu tiền mặt thì tiền đi qua két của ca đang mở (BR-04); mã phiếu phải được lưu trước khi gọi.
     */
    private function moveDrawer(int $voucherId, string $direction, string $fund, int $amount, ?string $occurredAt, object $actor): void
    {
        if ($fund === 'cash') {
            DrawerCash::forVoucher($voucherId, $direction, $amount, $direction === 'in' ? 'Thu theo phiếu' : 'Chi theo phiếu', (int) $actor->id, $occurredAt);
        }
    }

    /**
     * D08.18: Đính kèm hóa đơn/chứng từ vào phiếu trên disk `local` riêng tư.
     *
     * @param  array<string, mixed>  $meta
     */
    public function attachDocument(int $voucherId, UploadedFile $file, array $meta, object $actor): int
    {
        $voucher = DB::table('finance_vouchers')->where('id', $voucherId)->first();
        abort_unless($voucher !== null, 404, 'Không tìm thấy phiếu thu chi.');

        $kind = (string) ($meta['doc_kind'] ?? 'invoice');
        if (! array_key_exists($kind, self::DOC_KINDS)) {
            $kind = 'invoice';
        }

        $path = $file->store('d08-attachments/vouchers/'.$voucherId, 'local');
        abort_unless(is_string($path) && $path !== '', 422, 'Không thể lưu tệp chứng từ lên máy chủ.');

        $title = trim((string) ($meta['title'] ?? ''));
        if ($title === '') {
            $title = $file->getClientOriginalName() ?: ('Chứng từ phiếu #'.$voucherId);
        }

        try {
            return DB::transaction(function () use ($voucherId, $kind, $title, $path, $file, $actor): int {
                $structured = [
                    'module' => 'd08',
                    'voucher_id' => $voucherId,
                    'original_name' => $file->getClientOriginalName(),
                    'size' => $file->getSize(),
                ];

                $docId = (int) DB::table('document_records')->insertGetId([
                    'kind' => $kind,
                    'title' => mb_substr($title, 0, 160),
                    'file_path' => $path,
                    'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                    'status' => 'reviewed',
                    'structured_data' => json_encode($structured, JSON_UNESCAPED_UNICODE),
                    'uploaded_by' => (int) $actor->id,
                    'reviewed_by' => (int) $actor->id,
                    'reviewed_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                AuditService::record(
                    action: 'd08.document_attached',
                    subjectType: 'finance_voucher',
                    subjectId: $voucherId,
                    details: ['document_id' => $docId, 'kind' => $kind, 'title' => $title],
                    branchId: RbacService::defaultBranchId(),
                    actorId: (int) $actor->id,
                );

                return $docId;
            }, 3);
        } catch (\Throwable $e) {
            if (Storage::disk('local')->exists($path)) {
                Storage::disk('local')->delete($path);
            }

            throw $e;
        }
    }

    /**
     * @return Collection<int, object>
     */
    public function listAttachments(int $voucherId): Collection
    {
        return DB::table('document_records as d')
            ->leftJoin('users as u', 'u.id', '=', 'd.uploaded_by')
            ->select('d.*', 'u.name as uploader_name')
            ->where('d.file_path', 'like', 'd08-attachments/vouchers/'.$voucherId.'/%')
            ->orderByDesc('d.id')
            ->get()
            ->map(function (object $doc): object {
                $doc->meta = json_decode((string) ($doc->structured_data ?? '{}'), true) ?: [];

                return $doc;
            });
    }

    public function findAttachmentOrFail(int $docId): object
    {
        $doc = DB::table('document_records')
            ->where('id', $docId)
            ->where('file_path', 'like', 'd08-attachments/vouchers/%')
            ->first();

        abort_unless($doc !== null, 404, 'Không tìm thấy chứng từ đính kèm.');

        return $doc;
    }

    /**
     * D08.17: Danh sách mẫu lịch thu chi định kỳ.
     *
     * @return Collection<int, object>
     */
    public function listRecurring(): Collection
    {
        $today = now()->toDateString();
        $catNames = DB::table('finance_categories')->pluck('name', 'code');

        return DB::table('finance_recurring_templates as r')
            ->leftJoin('users as u', 'u.id', '=', 'r.created_by')
            ->select('r.*', 'u.name as creator_name')
            ->orderByDesc('r.id')
            ->get()
            ->map(function (object $row) use ($today, $catNames): object {
                $nextDue = substr((string) $row->next_due_date, 0, 10);
                $active = (bool) $row->active;

                return (object) [
                    'id' => (int) $row->id,
                    'code' => (string) $row->code,
                    'title' => (string) $row->title,
                    'direction' => (string) $row->direction,
                    'direction_label' => FinanceCategoryService::DIRECTIONS[$row->direction] ?? '',
                    'category_code' => (string) $row->category_code,
                    'category_name' => (string) ($catNames[$row->category_code] ?? $row->category_code),
                    'amount' => (int) $row->amount,
                    'amount_formatted' => MoneyService::formatVnd((int) $row->amount),
                    'fund' => (string) $row->fund,
                    'fund_label' => self::FUNDS[$row->fund] ?? '',
                    'frequency' => (string) $row->frequency,
                    'frequency_label' => self::FREQUENCIES[$row->frequency] ?? '',
                    'next_due_date' => $nextDue,
                    'is_due' => $active && $nextDue <= $today,
                    'counterparty' => (string) ($row->counterparty ?? ''),
                    'description' => (string) ($row->description ?? $row->title),
                    'active' => $active,
                    'generated_count' => (int) $row->generated_count,
                    'last_generated_at' => $row->last_generated_at,
                    'creator_name' => $row->creator_name,
                ];
            });
    }

    /**
     * D08.17: Tạo mẫu khoản thu chi định kỳ (chỉ lưu lịch nhắc / mẫu sinh phiếu nháp).
     *
     * @param  array<string, mixed>  $data
     */
    public function createRecurring(array $data, object $actor, ?string $idempotencyKey = null): object
    {
        $title = trim((string) $data['title']);
        $direction = (string) $data['direction'];
        $categoryCode = strtoupper(trim((string) $data['category_code']));
        $amount = (int) $data['amount'];
        $fund = (string) $data['fund'];
        $frequency = (string) $data['frequency'];
        $nextDue = CarbonImmutable::parse((string) $data['next_due_date'])->toDateString();

        abort_if($title === '', 422, 'Vui lòng nhập tên khoản định kỳ.');
        abort_if($amount <= 0, 422, 'Số tiền định kỳ phải lớn hơn 0.');
        abort_unless(in_array($frequency, array_keys(self::FREQUENCIES), true), 422, 'Chu kỳ định kỳ không hợp lệ.');
        abort_unless(in_array($fund, array_keys(self::FUNDS), true), 422, 'Quỹ tiền không hợp lệ.');
        $category = $this->assertCategoryAllowed($categoryCode, $direction);

        $payload = [
            'title' => $title,
            'direction' => $direction,
            'category_code' => (string) $category->code,
            'amount' => $amount,
            'fund' => $fund,
            'frequency' => $frequency,
            'next_due_date' => $nextDue,
            'counterparty' => trim((string) ($data['counterparty'] ?? '')),
            'description' => trim((string) ($data['description'] ?? $title)),
        ];

        $execute = function () use ($payload, $actor): array {
            $branchId = RbacService::defaultBranchId();
            $code = DocumentSequenceService::next('DK', $branchId, 'global', 4);
            $structured = $payload + [
                'code' => $code,
                'active' => true,
                'generated_count' => 0,
                'last_generated_at' => null,
            ];

            $id = (int) DB::table('finance_recurring_templates')->insertGetId([
                'code' => $code,
                'title' => mb_substr($payload['title'], 0, 160),
                'direction' => $payload['direction'],
                'category_code' => $payload['category_code'],
                'amount' => $payload['amount'],
                'fund' => $payload['fund'],
                'frequency' => $payload['frequency'],
                'next_due_date' => $payload['next_due_date'],
                'counterparty' => $payload['counterparty'] !== '' ? mb_substr($payload['counterparty'], 0, 120) : null,
                'description' => $payload['description'] !== '' ? mb_substr($payload['description'], 0, 255) : null,
                'active' => true,
                'generated_count' => 0,
                'branch_id' => $branchId,
                'created_by' => (int) $actor->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            AuditService::record(
                action: 'd08.recurring_created',
                subjectType: 'finance_recurring',
                subjectId: $id,
                details: $structured,
                branchId: $branchId,
                actorId: (int) $actor->id,
            );

            return [
                'resource_type' => 'finance_recurring',
                'resource_id' => $id,
                'status_code' => 201,
            ];
        };

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $res = IdempotencyService::run(
                scope: 'd08.recurring.create',
                key: $idempotencyKey,
                payload: $payload,
                callback: $execute,
                actorId: (int) $actor->id,
            );
            $recId = (int) $res['resource_id'];
        } else {
            $res = DB::transaction($execute, 3);
            $recId = (int) $res['resource_id'];
        }

        return $this->listRecurring()->firstWhere('id', $recId);
    }

    public function toggleRecurring(int $id, object $actor): object
    {
        DB::transaction(function () use ($id, $actor): void {
            $row = DB::table('finance_recurring_templates')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row !== null, 404, 'Không tìm thấy khoản định kỳ.');

            $nextActive = ! (bool) $row->active;
            DB::table('finance_recurring_templates')->where('id', $id)->update([
                'active' => $nextActive,
                'updated_at' => now(),
            ]);

            AuditService::record(
                action: 'd08.recurring_toggled',
                subjectType: 'finance_recurring',
                subjectId: $id,
                details: ['active' => $nextActive],
                branchId: RbacService::defaultBranchId(),
                actorId: (int) $actor->id,
            );
        }, 3);

        return $this->listRecurring()->firstWhere('id', $id);
    }

    /**
     * Sinh phiếu NHÁP từ một khoản định kỳ (KHÔNG tự ghi sổ quỹ hay đánh dấu đã trả).
     */
    public function generateRecurringDraft(int $id, object $actor, ?string $idempotencyKey = null): object
    {
        $execute = function () use ($id, $actor): array {
            $row = DB::table('finance_recurring_templates')->where('id', $id)->lockForUpdate()->first();
            abort_unless($row !== null, 404, 'Không tìm thấy khoản định kỳ.');
            abort_unless((bool) $row->active, 409, 'Khoản định kỳ đang tạm ngưng.');

            $meta = (array) $row;
            $dueDate = substr((string) $row->next_due_date, 0, 10);
            $sourceKey = 'd08:rec:'.$id.':'.$dueDate;

            $existingId = DB::table('finance_vouchers')->where('source_key', $sourceKey)->value('id');
            if ($existingId) {
                return [
                    'resource_type' => 'finance_voucher',
                    'resource_id' => (int) $existingId,
                    'status_code' => 200,
                ];
            }

            $direction = (string) ($meta['direction'] ?? 'out');
            $categoryCode = (string) ($meta['category_code'] ?? 'OTHER_EXPENSE');
            $amount = (int) ($meta['amount'] ?? 0);
            $fund = (string) ($meta['fund'] ?? 'bank');
            $description = trim((string) ($meta['description'] ?? $row->title)).' (Kỳ '.$dueDate.')';
            $branchId = RbacService::defaultBranchId();
            $prefix = $direction === 'in' ? 'PT' : 'PC';
            $voucherCode = DocumentSequenceService::next($prefix, $branchId, str_replace('-', '', $dueDate), 5);
            $nature = $this->categories->resolveNature($categoryCode, $direction);

            $voucherId = (int) DB::table('finance_vouchers')->insertGetId([
                'direction' => $direction,
                'category_code' => $categoryCode,
                'amount' => $amount,
                'fund' => $fund,
                'description' => mb_substr($description, 0, 255),
                'source_key' => $sourceKey,
                'status' => 'draft',
                'user_id' => (int) $actor->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->saveVoucherMeta($voucherId, $voucherCode, [
                'voucher_code' => $voucherCode,
                'nature' => $nature,
                'occurred_at' => $dueDate,
                'counterparty' => $meta['counterparty'] ?? null,
                'expense_period' => substr($dueDate, 0, 7),
                'recurring_id' => $id,
                'recurring_code' => $meta['code'] ?? ('DK-'.$id),
                'branch_id' => $branchId,
            ], (int) $actor->id);

            $meta['next_due_date'] = $this->advanceDate($dueDate, (string) ($meta['frequency'] ?? 'monthly'));
            DB::table('finance_recurring_templates')->where('id', $id)->update([
                'next_due_date' => $meta['next_due_date'],
                'generated_count' => (int) $row->generated_count + 1,
                'last_generated_at' => now(),
                'updated_at' => now(),
            ]);

            AuditService::record(
                action: 'd08.recurring_draft_generated',
                subjectType: 'finance_voucher',
                subjectId: $voucherId,
                details: [
                    'recurring_id' => $id,
                    'due_date' => $dueDate,
                    'next_due_date' => $meta['next_due_date'],
                    'voucher_code' => $voucherCode,
                    'status' => 'draft',
                ],
                branchId: $branchId,
                actorId: (int) $actor->id,
            );

            return [
                'resource_type' => 'finance_voucher',
                'resource_id' => $voucherId,
                'status_code' => 201,
            ];
        };

        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $res = IdempotencyService::run(
                scope: 'd08.recurring.generate.'.$id,
                key: $idempotencyKey,
                payload: ['recurring_id' => $id],
                callback: $execute,
                actorId: (int) $actor->id,
            );

            return $this->findVoucherOrFail((int) $res['resource_id']);
        }

        $res = DB::transaction($execute, 3);

        return $this->findVoucherOrFail((int) $res['resource_id']);
    }

    /**
     * Sinh phiếu nháp cho tất cả các khoản định kỳ đang hoạt động và đã đến hạn.
     *
     * @return list<object>
     */
    public function generateDueRecurringDrafts(object $actor): array
    {
        $dueItems = $this->listRecurring()->filter(fn (object $item): bool => $item->is_due);
        $created = [];
        foreach ($dueItems as $item) {
            $created[] = $this->generateRecurringDraft($item->id, $actor);
        }

        return $created;
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return Collection<int, object>
     */
    public function hydrateVouchers(Collection $rows): Collection
    {
        if ($rows->isEmpty()) {
            return collect();
        }

        $ids = $rows->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $metaMap = $this->loadVoucherMetaMap($ids);
        $categories = DB::table('finance_categories')->get()->keyBy(fn (object $c) => strtolower((string) $c->code));
        $approvers = DB::table('users')->pluck('name', 'id');

        $attachmentCounts = DB::table('document_records')
            ->where('file_path', 'like', 'd08-attachments/vouchers/%')
            ->get(['id', 'file_path'])
            ->groupBy(function (object $doc): int {
                if (preg_match('#^d08-attachments/vouchers/(\d+)/#', (string) $doc->file_path, $m)) {
                    return (int) $m[1];
                }

                return 0;
            })
            ->map->count();

        $natureLabels = $this->categories->natureLabels();

        return $rows->map(function (object $row) use ($metaMap, $categories, $approvers, $attachmentCounts, $natureLabels): object {
            $id = (int) $row->id;
            $meta = $metaMap[$id] ?? [];
            $lowerCode = strtolower((string) $row->category_code);
            $cat = $categories->get($lowerCode);

            $nature = (string) ($meta['nature'] ?? ($cat->nature ?? $this->categories->resolveNature((string) $row->category_code, (string) $row->direction)));
            $occurredDate = (string) ($meta['occurred_at'] ?? substr((string) $row->created_at, 0, 10));
            $paidDate = $row->status === 'posted'
                ? (string) ($meta['paid_at'] ?? substr((string) $row->updated_at, 0, 10))
                : null;

            $row->id = $id;
            $row->amount = (int) $row->amount;
            $row->amount_formatted = MoneyService::formatVnd((int) $row->amount);
            $row->voucher_code = (string) ($meta['voucher_code'] ?? $this->deriveDisplayCode($row));
            $row->direction_label = FinanceCategoryService::DIRECTIONS[$row->direction] ?? $row->direction;
            $row->fund_label = self::FUNDS[$row->fund] ?? $row->fund;
            $row->status_label = self::STATUSES[$row->status] ?? $row->status;
            $row->category_name = $cat ? (string) $cat->name : $this->fallbackCategoryName((string) $row->category_code);
            $row->nature = $nature;
            $row->nature_label = $natureLabels[$nature] ?? $nature;
            $row->occurred_date = $occurredDate;
            $row->paid_date = $paidDate;
            $row->counterparty = $meta['counterparty'] ?? null;
            $row->expense_period = $meta['expense_period'] ?? null;
            $row->invoice_no = $meta['invoice_no'] ?? null;
            $row->campaign_code = $meta['campaign_code'] ?? null;
            $row->equipment_name = $meta['equipment_name'] ?? null;
            $row->shipping_scope = $meta['shipping_scope'] ?? null;
            $row->shipping_scope_label = $row->shipping_scope ? (self::SHIPPING_SCOPES[$row->shipping_scope] ?? $row->shipping_scope) : null;
            $row->reason = $meta['reason'] ?? ($meta['reject_reason'] ?? null);
            $row->approved_by = isset($meta['approved_by']) ? (int) $meta['approved_by'] : null;
            $row->approved_by_name = $row->approved_by ? ($approvers[$row->approved_by] ?? null) : null;
            $row->approved_at = $meta['approved_at'] ?? null;
            $row->reversal_of_id = isset($meta['reversal_of_id']) ? (int) $meta['reversal_of_id'] : null;
            $row->reversal_of_code = $meta['reversal_of_code'] ?? null;
            $row->original_direction = $meta['original_direction'] ?? null;
            $row->original_nature = $meta['original_nature'] ?? null;
            $row->reversal_mode = $meta['reversal_mode'] ?? null;
            $row->reversed_by_id = isset($meta['reversed_by_id']) ? (int) $meta['reversed_by_id'] : null;
            $row->reversed_by_code = $meta['reversed_by_code'] ?? null;
            $row->recurring_id = isset($meta['recurring_id']) ? (int) $meta['recurring_id'] : null;
            $row->attachment_count = (int) ($attachmentCounts[$id] ?? 0);
            $row->is_over_manager_limit = (int) $row->amount > self::MANAGER_APPROVAL_LIMIT;

            return $row;
        });
    }

    private function assertCategoryAllowed(string $categoryCode, string $direction): object
    {
        abort_if(
            $this->categories->isReservedSalesCategory($categoryCode),
            422,
            'Doanh thu bán hàng được tổng hợp tự động từ POS, không được tạo phiếu thu tay để tránh cộng trùng.'
        );

        $category = DB::table('finance_categories')
            ->whereRaw('LOWER(code) = ?', [strtolower($categoryCode)])
            ->first();

        abort_unless($category !== null, 422, 'Danh mục thu chi không tồn tại.');
        abort_unless((bool) $category->active, 422, 'Danh mục thu chi đã ngừng hoạt động.');
        abort_if(
            $this->categories->isReservedSalesCategory((string) $category->code, (string) $category->nature),
            422,
            'Doanh thu bán hàng được tổng hợp tự động từ POS, không được tạo phiếu thu tay để tránh cộng trùng.'
        );
        abort_unless(
            (string) $category->direction === $direction,
            422,
            'Danh mục được chọn không khớp loại phiếu thu/chi.'
        );

        return $category;
    }

    private function writeCashBookOnce(
        string $occurredAt,
        string $fund,
        string $direction,
        int $amount,
        string $categoryCode,
        string $description,
        string $voucherSourceKey,
        int $actorId,
    ): void {
        $cashBookKey = 'voucher:'.$voucherSourceKey;
        if (DB::table('finance_cash_book')->where('source_key', $cashBookKey)->exists()) {
            return;
        }

        DB::table('finance_cash_book')->insert([
            'occurred_at' => $occurredAt,
            'fund' => $fund,
            'direction' => $direction,
            'amount' => $amount,
            'category_code' => $categoryCode,
            'description' => mb_substr($description, 0, 255),
            'source_key' => $cashBookKey,
            'user_id' => $actorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  list<int>  $voucherIds
     * @return array<int, array<string, mixed>>
     */
    private function loadVoucherMetaMap(array $voucherIds): array
    {
        if ($voucherIds === []) {
            return [];
        }

        $columns = array_merge(array_keys(self::META_COLUMNS), self::META_INT_COLUMNS, self::META_TIMESTAMP_COLUMNS, ['recurring_template_id', 'extra']);
        $rows = DB::table('finance_vouchers')->whereIn('id', $voucherIds)->get(array_merge(['id'], $columns));

        $map = [];
        foreach ($rows as $row) {
            $meta = json_decode((string) ($row->extra ?? '{}'), true) ?: [];
            foreach (self::META_COLUMNS as $column => $length) {
                if ($row->{$column} !== null && $row->{$column} !== '') {
                    $meta[$column] = (string) $row->{$column};
                }
            }
            foreach (self::META_INT_COLUMNS as $column) {
                if ($row->{$column} !== null) {
                    $meta[$column] = (int) $row->{$column};
                }
            }
            foreach (self::META_TIMESTAMP_COLUMNS as $column) {
                if ($row->{$column} !== null) {
                    $meta[$column] = CarbonImmutable::parse((string) $row->{$column})->toIso8601String();
                }
            }
            if ($row->recurring_template_id !== null) {
                $meta['recurring_id'] = (int) $row->recurring_template_id;
            }
            foreach (['occurred_at', 'paid_at'] as $dateColumn) {
                if (isset($meta[$dateColumn])) {
                    $meta[$dateColumn] = substr($meta[$dateColumn], 0, 10);
                }
            }
            $map[(int) $row->id] = $meta;
        }

        return $map;
    }

    /**
     * Voucher metadata columns on finance_vouchers (chief contract D08, 2026-12-06) => max length.
     *
     * @var array<string, int>
     */
    private const META_COLUMNS = [
        'voucher_code' => 40, 'nature' => 30, 'occurred_at' => 10, 'paid_at' => 10, 'counterparty' => 120,
        'expense_period' => 30, 'invoice_no' => 60, 'campaign_code' => 60, 'equipment_name' => 120,
        'shipping_scope' => 30, 'reason' => 255, 'reject_reason' => 255, 'reversal_mode' => 20,
    ];

    /**
     * @var list<string>
     */
    private const META_INT_COLUMNS = ['branch_id', 'approved_by', 'rejected_by', 'reversal_of_id', 'reversed_by_id'];

    /**
     * @var list<string>
     */
    private const META_TIMESTAMP_COLUMNS = ['approved_at', 'rejected_at'];

    /**
     * Persist the full metadata of a voucher: known keys go to their columns, anything else to finance_vouchers.extra.
     *
     * @param  array<string, mixed>  $meta
     */
    private function saveVoucherMeta(int $voucherId, string $voucherCode, array $meta, int $actorId): void
    {
        $meta['voucher_code'] ??= $voucherCode;
        $update = ['updated_at' => now()];
        foreach (self::META_COLUMNS as $column => $length) {
            $value = $meta[$column] ?? null;
            $update[$column] = $value === null || $value === '' ? null : mb_substr((string) $value, 0, $length);
            unset($meta[$column]);
        }
        foreach (self::META_INT_COLUMNS as $column) {
            $update[$column] = isset($meta[$column]) && $meta[$column] !== '' ? (int) $meta[$column] : null;
            unset($meta[$column]);
        }
        foreach (self::META_TIMESTAMP_COLUMNS as $column) {
            $update[$column] = ! empty($meta[$column]) ? CarbonImmutable::parse((string) $meta[$column]) : null;
            unset($meta[$column]);
        }
        $update['recurring_template_id'] = isset($meta['recurring_id']) ? (int) $meta['recurring_id'] : null;
        unset($meta['recurring_id']);
        $update['extra'] = $meta === [] ? null : json_encode($meta, JSON_UNESCAPED_UNICODE);

        DB::table('finance_vouchers')->where('id', $voucherId)->update($update);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function extractMetaFromInput(array $data, string $occurredAt, int $branchId): array
    {
        $clean = fn (?string $key): ?string => isset($data[$key]) && trim((string) $data[$key]) !== ''
            ? trim((string) $data[$key])
            : null;

        return array_filter([
            'occurred_at' => $occurredAt,
            'counterparty' => $clean('counterparty'),
            'expense_period' => $clean('expense_period'),
            'invoice_no' => $clean('invoice_no'),
            'campaign_code' => $clean('campaign_code'),
            'equipment_name' => $clean('equipment_name'),
            'shipping_scope' => $clean('shipping_scope'),
            'reason' => $clean('reason'),
            'branch_id' => $branchId,
        ], fn ($val) => $val !== null);
    }

    private function advanceDate(string $date, string $frequency): string
    {
        $dt = CarbonImmutable::parse($date);

        return match ($frequency) {
            'daily' => $dt->addDay()->toDateString(),
            'weekly' => $dt->addWeek()->toDateString(),
            'quarterly' => $dt->addMonthsNoOverflow(3)->toDateString(),
            'yearly' => $dt->addYear()->toDateString(),
            default => $dt->addMonthNoOverflow()->toDateString(),
        };
    }

    private function deriveDisplayCode(object $row): string
    {
        if (str_starts_with((string) $row->source_key, 'd08:')) {
            return substr((string) $row->source_key, 4);
        }

        return ($row->direction === 'in' ? 'PT-' : 'PC-').str_pad((string) $row->id, 5, '0', STR_PAD_LEFT);
    }

    private function fallbackCategoryName(string $code): string
    {
        return match (strtolower(trim($code))) {
            'salary', 'payroll' => 'Chi lương nhân viên',
            'supplier_debt', 'inventory_purchase' => 'Thanh toán NCC / Nhập hàng',
            'other_debt', 'debt_payment' => 'Thanh toán công nợ',
            'asset' => 'Mua sắm tài sản',
            'maintenance' => 'Bảo trì / Sửa chữa',
            'rent' => 'Chi phí mặt bằng',
            'utilities' => 'Chi phí điện, nước',
            'marketing' => 'Chi phí Marketing',
            'shipping_ops' => 'Chi phí vận chuyển',
            'other_expense' => 'Chi phí khác',
            'other_income' => 'Thu nhập khác',
            'capital_in' => 'Góp vốn chủ sở hữu',
            'capital_out' => 'Rút vốn chủ sở hữu',
            default => $code,
        };
    }
}
