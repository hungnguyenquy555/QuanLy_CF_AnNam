<?php

namespace App\Domains\Crm\Services\E01_Crm;

use App\Domains\Shared\AuditService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * E01.17 — Nhóm khách hàng: nhóm tĩnh (chọn tay), nhóm VIP được duyệt (E01.14) hoặc nhóm điều kiện động.
 * Dùng lại bảng `crm_segments` / `crm_segment_members` của CRM cũ (`kind` = manual | consent | vip | dynamic).
 */
final class CustomerGroupService
{
    public const KINDS = [
        'manual' => 'Nhóm tĩnh (chọn khách)',
        'vip' => 'Nhóm VIP được duyệt',
        'dynamic' => 'Nhóm điều kiện động',
        'consent' => 'Khách đồng ý nhận email (cũ)',
    ];

    public const RULE_KEYS = ['class', 'tier', 'tag', 'consent'];

    /**
     * @return Collection<int, object>
     */
    public function all(): Collection
    {
        $counts = DB::table('crm_segment_members')->groupBy('segment_id')->selectRaw('segment_id, COUNT(*) as cnt')->pluck('cnt', 'segment_id');

        return DB::table('crm_segments')->orderBy('name')->get()->map(function (object $segment) use ($counts): object {
            $segment->kind_label = self::KINDS[$segment->kind] ?? $segment->kind;
            $segment->rules_array = $this->rules($segment);
            $segment->member_count = $segment->kind === 'dynamic' ? null : (int) ($counts[$segment->id] ?? 0);

            return $segment;
        });
    }

    public function find(int $id): object
    {
        $segment = DB::table('crm_segments')->find($id);
        abort_unless($segment, 404, 'Không tìm thấy nhóm khách hàng.');

        return $segment;
    }

    /**
     * @param  array{name: string, kind: string, rules?: array<string, string|null>, customer_ids?: list<int>}  $data
     */
    public function create(array $data): int
    {
        $rules = [];
        if ($data['kind'] === 'dynamic') {
            $rules = array_filter(array_intersect_key($data['rules'] ?? [], array_flip(self::RULE_KEYS)), fn ($value): bool => $value !== null && $value !== '');
            abort_if($rules === [], 422, 'Nhóm điều kiện động cần ít nhất một điều kiện.');
        }

        return DB::transaction(function () use ($data, $rules): int {
            $id = (int) DB::table('crm_segments')->insertGetId([
                'name' => $data['name'],
                'kind' => $data['kind'],
                'rules' => json_encode($rules, JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($data['kind'] !== 'dynamic') {
                $this->addMembers($id, $data['customer_ids'] ?? [], false);
            }
            AuditService::record('e01.group.created', 'crm_segment', $id, ['name' => $data['name'], 'kind' => $data['kind'], 'rules' => $rules]);

            return $id;
        });
    }

    /**
     * @param  list<int>  $customerIds
     */
    public function addMembers(int $segmentId, array $customerIds, bool $audit = true): int
    {
        $segment = $this->find($segmentId);
        abort_if($segment->kind === 'dynamic', 422, 'Nhóm điều kiện động tự tính thành viên, không thêm tay.');
        $valid = DB::table('customers')->whereIntegerInRaw('id', $customerIds)->whereNull('merged_into_id')->pluck('id');
        $added = 0;
        foreach ($valid as $customerId) {
            $added += DB::table('crm_segment_members')->insertOrIgnore([
                'segment_id' => $segmentId, 'customer_id' => $customerId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        if ($audit) {
            AuditService::record('e01.group.members_added', 'crm_segment', $segmentId, ['customer_ids' => $valid->all(), 'added' => $added]);
        }

        return $added;
    }

    public function removeMember(int $segmentId, int $customerId): void
    {
        $this->find($segmentId);
        DB::table('crm_segment_members')->where('segment_id', $segmentId)->where('customer_id', $customerId)->delete();
        AuditService::record('e01.group.member_removed', 'crm_segment', $segmentId, ['customer_id' => $customerId]);
    }

    /**
     * @return array<string, string>
     */
    public function rules(object $segment): array
    {
        $decoded = json_decode((string) ($segment->rules ?? '[]'), true);

        return is_array($decoded) ? array_map('strval', array_intersect_key($decoded, array_flip(self::RULE_KEYS))) : [];
    }

    /**
     * Khách (dòng danh bạ) có thỏa điều kiện của nhóm động không.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $rules
     */
    public function matches(array $row, array $rules): bool
    {
        if (isset($rules['class']) && ! in_array($rules['class'], $row['classes'], true)) {
            return false;
        }
        if (isset($rules['tier']) && $row['tier'] !== $rules['tier']) {
            return false;
        }
        if (isset($rules['tag']) && ! in_array(mb_strtolower($rules['tag']), $row['tags'], true)) {
            return false;
        }
        if (isset($rules['consent'])) {
            $field = $rules['consent'] === 'sms' ? 'marketing_sms' : 'marketing_email';
            if (! $row[$field]) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<int>|null null = nhóm động (lọc theo điều kiện)
     */
    public function staticMemberIds(object $segment): ?array
    {
        if ($segment->kind === 'dynamic') {
            return null;
        }

        return DB::table('crm_segment_members')->where('segment_id', $segment->id)->pluck('customer_id')->map(fn ($id): int => (int) $id)->all();
    }
}
