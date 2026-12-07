<?php

namespace App\Domains\Management\Services\D11_Asset;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\PaymentService;
use App\Domains\Shared\RbacService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lịch bảo trì / vệ sinh, sửa chữa và chi phí sửa chữa trên `asset_maintenances` (D11.03, D11.05, D11.12..D11.15).
 *
 * - Bản ghi đã hoàn thành không sửa/xóa; lịch chưa làm chỉ hủy có lý do (BR-04).
 * - Chi phí sửa chữa đã trả ghi đúng 1 phiếu chi `maintenance` qua PaymentService::postFinanceVoucher,
 *   source_key `d11:maintenance:<id>` duy nhất + IdempotencyService (BR-06).
 */
final class MaintenanceService
{
    public const KINDS = [
        'maintenance' => 'Bảo trì định kỳ',
        'cleaning' => 'Vệ sinh',
        'repair' => 'Sửa chữa',
    ];

    public const STATUSES = [
        'scheduled' => 'Đã lên lịch / đang xử lý',
        'completed' => 'Hoàn thành',
        'cancelled' => 'Đã hủy',
    ];

    public const COST_METHODS = [
        'none' => 'Chưa trả / đã ghi ở Thu chi D08 (không ghi phiếu chi)',
        'cash' => 'Đã trả bằng tiền mặt',
        'bank' => 'Đã trả bằng chuyển khoản',
    ];

    public const DEFAULT_WARNING_DAYS = 7;

    public const VOUCHER_CATEGORY = 'maintenance';

    public static function costSourceKey(int $maintenanceId): string
    {
        return 'd11:maintenance:'.$maintenanceId;
    }

    public function __construct(
        private readonly AssetService $assets,
    ) {}

    /**
     * @return Collection<int, object>
     */
    public function forAsset(int $assetId, bool $withCost): Collection
    {
        return DB::table('asset_maintenances as m')
            ->leftJoin('users as u', 'u.id', '=', 'm.performed_by')
            ->select('m.*', 'u.name as assignee_name')
            ->where('m.business_asset_id', $assetId)
            ->orderByRaw("case when m.status = 'scheduled' then 0 else 1 end")
            ->orderByDesc('m.scheduled_on')
            ->orderByDesc('m.id')
            ->get()
            ->map(fn (object $row): object => $this->hydrate($row, $withCost));
    }

    public function find(int $id, bool $withCost): object
    {
        $row = DB::table('asset_maintenances as m')
            ->leftJoin('users as u', 'u.id', '=', 'm.performed_by')
            ->select('m.*', 'u.name as assignee_name')
            ->where('m.id', $id)
            ->first();
        abort_unless($row !== null, 404, 'Không tìm thấy lịch bảo trì / sửa chữa.');

        return $this->hydrate($row, $withCost);
    }

    /**
     * D11.12 / D11.14: Lập lịch bảo trì, vệ sinh hoặc ghi nhận sự cố cần sửa chữa, có người phụ trách.
     *
     * @param  array<string, mixed>  $data
     * @return array{maintenance: object, replayed: bool}
     */
    public function schedule(int $assetId, array $data, object $actor, string $requestKey): array
    {
        $kind = (string) $data['kind'];
        $note = trim((string) ($data['note'] ?? ''));
        $scheduledOn = (string) ($data['scheduled_on'] ?? CarbonImmutable::now()->toDateString());
        $assignee = isset($data['performed_by']) && $data['performed_by'] !== '' ? (int) $data['performed_by'] : null;

        abort_unless(array_key_exists($kind, self::KINDS), 422, 'Loại công việc không hợp lệ.');
        abort_if($kind === 'repair' && $note === '', 422, 'Vui lòng mô tả sự cố cần sửa chữa.');
        if ($assignee !== null) {
            abort_unless(DB::table('users')->where('id', $assignee)->where('active', true)->exists(), 422, 'Người phụ trách không tồn tại hoặc đã ngừng hoạt động.');
        }

        $payload = ['asset_id' => $assetId, 'kind' => $kind, 'scheduled_on' => $scheduledOn, 'performed_by' => $assignee, 'note' => $note];
        $result = IdempotencyService::run('d11.maintenance.schedule', $requestKey, $payload, function () use ($assetId, $kind, $note, $scheduledOn, $assignee, $actor): array {
            $asset = $this->assets->lock($assetId);
            abort_if($asset->status === 'disposed', 409, 'Tài sản đã thanh lý, không lập lịch được.');

            $now = now();
            $id = (int) DB::table('asset_maintenances')->insertGetId([
                'business_asset_id' => $assetId,
                'kind' => $kind,
                'scheduled_on' => $scheduledOn,
                'cost' => 0,
                'status' => 'scheduled',
                'note' => $note !== '' ? mb_substr($note, 0, 255) : null,
                'issue' => $kind === 'repair' && $note !== '' ? mb_substr($note, 0, 255) : null,
                'performed_by' => $assignee,
                'created_by' => (int) $actor->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            AuditService::record(
                action: 'd11.maintenance_scheduled',
                subjectType: 'asset_maintenance',
                subjectId: $id,
                details: ['asset_id' => $assetId, 'kind' => $kind, 'scheduled_on' => $scheduledOn, 'performed_by' => $assignee],
                reason: $note !== '' ? $note : null,
                branchId: RbacService::defaultBranchId(),
                actorId: (int) $actor->id,
            );

            if ($kind === 'repair' && in_array($asset->status, ['in_use', 'broken'], true)) {
                $this->assets->setStatus($assetId, (string) $asset->status, 'maintenance', 'Ghi nhận sửa chữa #'.$id.': '.$note, (int) $actor->id);
            }

            return ['resource_type' => 'asset_maintenance', 'resource_id' => $id, 'status_code' => 201];
        }, actorId: (int) $actor->id);

        return [
            'maintenance' => $this->find((int) $result['resource_id'], AssetService::canSeeCost($actor)),
            'replayed' => (bool) ($result['_replayed'] ?? false),
        ];
    }

    /**
     * D11.14: Hoàn thành bảo trì / sửa chữa; tùy chọn hẹn lần bảo trì kế tiếp (D11.03, D11.05).
     *
     * @param  array<string, mixed>  $data
     * @return array{maintenance: object, next_id: int|null}
     */
    public function complete(int $id, array $data, object $actor): array
    {
        $completedOn = (string) $data['completed_on'];
        $nextOn = isset($data['next_scheduled_on']) && $data['next_scheduled_on'] !== '' ? (string) $data['next_scheduled_on'] : null;
        abort_if($completedOn > CarbonImmutable::now()->toDateString(), 422, 'Ngày hoàn thành không được ở tương lai.');
        abort_if($nextOn !== null && $nextOn <= $completedOn, 422, 'Ngày bảo trì kế tiếp phải sau ngày hoàn thành.');

        $nextId = DB::transaction(function () use ($id, $completedOn, $nextOn, $actor): ?int {
            $record = DB::table('asset_maintenances')->where('id', $id)->lockForUpdate()->first();
            abort_unless($record !== null, 404, 'Không tìm thấy lịch bảo trì / sửa chữa.');
            abort_unless($record->status === 'scheduled', 409, 'Chỉ công việc đang lên lịch mới được hoàn thành.');
            abort_if($nextOn !== null && $record->kind === 'repair', 422, 'Sửa chữa không lập lịch lặp lại.');
            $asset = $this->assets->lock((int) $record->business_asset_id);
            abort_if($asset->status === 'disposed', 409, 'Tài sản đã thanh lý.');

            DB::table('asset_maintenances')->where('id', $id)->update([
                'status' => 'completed',
                'completed_on' => $completedOn,
                'updated_at' => now(),
            ]);
            AuditService::record(
                action: 'd11.maintenance_completed',
                subjectType: 'asset_maintenance',
                subjectId: $id,
                details: ['asset_id' => (int) $asset->id, 'kind' => $record->kind, 'completed_on' => $completedOn, 'next_scheduled_on' => $nextOn],
                before: ['status' => 'scheduled'],
                after: ['status' => 'completed', 'completed_on' => $completedOn],
                branchId: RbacService::defaultBranchId(),
                actorId: (int) $actor->id,
            );

            $openRepairs = DB::table('asset_maintenances')->where('business_asset_id', $asset->id)
                ->where('kind', 'repair')->where('status', 'scheduled')->exists();
            if ($record->kind === 'repair' && $asset->status === 'maintenance' && ! $openRepairs) {
                $this->assets->setStatus((int) $asset->id, 'maintenance', 'in_use', 'Hoàn thành sửa chữa #'.$id, (int) $actor->id);
            }

            if ($nextOn === null) {
                return null;
            }
            $nextId = (int) DB::table('asset_maintenances')->insertGetId([
                'business_asset_id' => $asset->id,
                'kind' => $record->kind,
                'scheduled_on' => $nextOn,
                'cost' => 0,
                'status' => 'scheduled',
                'note' => $record->note,
                'performed_by' => $record->performed_by,
                'created_by' => (int) $actor->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            AuditService::record(
                action: 'd11.maintenance_scheduled',
                subjectType: 'asset_maintenance',
                subjectId: $nextId,
                details: ['asset_id' => (int) $asset->id, 'kind' => $record->kind, 'scheduled_on' => $nextOn, 'after_maintenance_id' => $id],
                branchId: RbacService::defaultBranchId(),
                actorId: (int) $actor->id,
            );

            return $nextId;
        }, 3);

        return ['maintenance' => $this->find($id, AssetService::canSeeCost($actor)), 'next_id' => $nextId];
    }

    /**
     * Hủy lịch chưa thực hiện (có lý do). Bản ghi đã hoàn thành không hủy được.
     */
    public function cancel(int $id, string $reason, object $actor): object
    {
        DB::transaction(function () use ($id, $reason, $actor): void {
            $record = DB::table('asset_maintenances')->where('id', $id)->lockForUpdate()->first();
            abort_unless($record !== null, 404, 'Không tìm thấy lịch bảo trì / sửa chữa.');
            abort_unless($record->status === 'scheduled', 409, 'Chỉ hủy được công việc chưa hoàn thành.');

            DB::table('asset_maintenances')->where('id', $id)->update(['status' => 'cancelled', 'cancel_reason' => mb_substr($reason, 0, 255), 'updated_at' => now()]);
            AuditService::record(
                action: 'd11.maintenance_cancelled',
                subjectType: 'asset_maintenance',
                subjectId: $id,
                details: ['asset_id' => (int) $record->business_asset_id, 'kind' => $record->kind],
                before: ['status' => 'scheduled'],
                after: ['status' => 'cancelled'],
                reason: $reason,
                branchId: RbacService::defaultBranchId(),
                actorId: (int) $actor->id,
            );
        });

        return $this->find($id, AssetService::canSeeCost($actor));
    }

    /**
     * D11.15: Ghi chi phí sửa chữa / bảo trì; nếu đã trả thì ghi đúng 1 phiếu chi (không trùng).
     *
     * @return array{maintenance: object, voucher_id: int|null, replayed: bool}
     */
    public function recordCost(int $id, int $cost, string $method, object $actor, string $requestKey): array
    {
        abort_unless(AssetService::canSeeCost($actor), 403, 'Chỉ Chủ quán hoặc Kế toán được ghi chi phí sửa chữa.');
        abort_unless(array_key_exists($method, self::COST_METHODS), 422, 'Cách ghi nhận thanh toán không hợp lệ.');
        abort_if($cost <= 0, 422, 'Chi phí phải là số nguyên VND lớn hơn 0.');

        $result = IdempotencyService::run('d11.maintenance.cost', $requestKey, ['maintenance_id' => $id, 'cost' => $cost, 'method' => $method], function () use ($id, $cost, $method, $actor): array {
            $record = DB::table('asset_maintenances')->where('id', $id)->lockForUpdate()->first();
            abort_unless($record !== null, 404, 'Không tìm thấy lịch bảo trì / sửa chữa.');
            abort_unless($record->status === 'completed', 409, 'Chỉ ghi chi phí cho công việc đã hoàn thành.');
            $sourceKey = self::costSourceKey($id);
            abort_if(
                DB::table('finance_vouchers')->where('source_key', $sourceKey)->exists(),
                409,
                'Chi phí này đã có phiếu chi, không ghi lần hai. Điều chỉnh bằng chứng từ đảo ở Thu chi (D08).'
            );
            $asset = DB::table('business_assets')->where('id', $record->business_asset_id)->first();

            $before = (int) $record->cost;
            DB::table('asset_maintenances')->where('id', $id)->update(['cost' => $cost, 'updated_at' => now()]);

            $voucherId = null;
            if ($method !== 'none') {
                $voucherId = PaymentService::postFinanceVoucher(
                    'out',
                    self::VOUCHER_CATEGORY,
                    $cost,
                    $method,
                    self::KINDS[$record->kind].' '.AssetService::displayCode((int) $asset->id).' · '.$asset->name.' · phiếu #'.$id,
                    $sourceKey,
                    (int) $actor->id,
                );
                AssetService::tagVoucher($voucherId, (string) $asset->name, 'maintenance');
                DB::table('asset_maintenances')->where('id', $id)->update(['finance_voucher_id' => $voucherId]);
            }

            AuditService::record(
                action: 'd11.maintenance_cost_recorded',
                subjectType: 'asset_maintenance',
                subjectId: $id,
                details: ['asset_id' => (int) $asset->id, 'cost' => $cost, 'method' => $method, 'finance_voucher_id' => $voucherId],
                before: ['cost' => $before],
                after: ['cost' => $cost],
                branchId: RbacService::defaultBranchId(),
                actorId: (int) $actor->id,
            );

            return ['resource_type' => 'asset_maintenance', 'resource_id' => $id, 'voucher_id' => $voucherId, 'status_code' => 201];
        }, actorId: (int) $actor->id);

        return [
            'maintenance' => $this->find($id, true),
            'voucher_id' => isset($result['voucher_id']) ? (int) $result['voucher_id'] : null,
            'replayed' => (bool) ($result['_replayed'] ?? false),
        ];
    }

    /**
     * D11.13: Cảnh báo lịch bảo trì / vệ sinh / sửa chữa quá hạn hoặc sắp đến hạn trong N ngày.
     *
     * @return array{warning_days: int, overdue: list<array<string, mixed>>, due_soon: list<array<string, mixed>>}
     */
    public function alerts(?int $warningDays = null, ?string $today = null): array
    {
        $warningDays = $warningDays ?? self::DEFAULT_WARNING_DAYS;
        $todayDate = CarbonImmutable::parse($today ?? CarbonImmutable::now()->toDateString());
        $limit = $todayDate->addDays($warningDays)->toDateString();

        $rows = DB::table('asset_maintenances as m')
            ->join('business_assets as a', 'a.id', '=', 'm.business_asset_id')
            ->leftJoin('users as u', 'u.id', '=', 'm.performed_by')
            ->where('m.status', 'scheduled')
            ->where('a.status', '!=', 'disposed')
            ->whereNotNull('m.scheduled_on')
            ->where('m.scheduled_on', '<=', $limit)
            ->orderBy('m.scheduled_on')
            ->get(['m.id', 'm.kind', 'm.scheduled_on', 'm.note', 'a.id as asset_id', 'a.name as asset_name', 'u.name as assignee_name']);

        $overdue = [];
        $dueSoon = [];
        foreach ($rows as $row) {
            $dueOn = substr((string) $row->scheduled_on, 0, 10);
            $days = (int) $todayDate->diffInDays(CarbonImmutable::parse($dueOn), false);
            $item = [
                'maintenance_id' => (int) $row->id,
                'asset_id' => (int) $row->asset_id,
                'asset_code' => AssetService::displayCode((int) $row->asset_id),
                'asset_name' => (string) $row->asset_name,
                'kind' => (string) $row->kind,
                'kind_label' => self::KINDS[$row->kind] ?? (string) $row->kind,
                'scheduled_on' => $dueOn,
                'days_to_due' => $days,
                'assignee' => $row->assignee_name,
                'note' => $row->note,
            ];
            if ($days < 0) {
                $overdue[] = $item;
            } else {
                $dueSoon[] = $item;
            }
        }

        return ['warning_days' => $warningDays, 'overdue' => $overdue, 'due_soon' => $dueSoon];
    }

    private function hydrate(object $row, bool $withCost): object
    {
        $row->id = (int) $row->id;
        $row->kind_label = self::KINDS[$row->kind] ?? (string) $row->kind;
        $row->status_label = self::STATUSES[$row->status] ?? (string) $row->status;
        $row->scheduled_on = $row->scheduled_on !== null ? substr((string) $row->scheduled_on, 0, 10) : null;
        $row->completed_on = $row->completed_on !== null ? substr((string) $row->completed_on, 0, 10) : null;
        if ($withCost) {
            $row->cost = (int) $row->cost;
            $row->finance_voucher_id = DB::table('finance_vouchers')->where('source_key', self::costSourceKey($row->id))->value('id');
        } else {
            unset($row->cost);
        }

        return $row;
    }
}
