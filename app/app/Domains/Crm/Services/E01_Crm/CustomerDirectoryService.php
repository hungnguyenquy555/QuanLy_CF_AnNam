<?php

namespace App\Domains\Crm\Services\E01_Crm;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * E01.19 — Tìm kiếm và lọc khách hàng (tên, mã, liên hệ, nhóm, hạng, phân loại, nhãn); tra cứu tại quầy theo liên hệ.
 */
final class CustomerDirectoryService
{
    public const MAX_ROWS = 500;

    public function __construct(
        private readonly CustomerInsightService $insights,
        private readonly CustomerGroupService $groups,
    ) {}

    /**
     * @param  array{q?: string|null, tier?: string|null, class?: string|null, tag?: string|null, group_id?: int|string|null, include_merged?: bool|string|null}  $filters
     * @return list<array<string, mixed>>
     */
    public function search(array $filters, bool $fullContact): array
    {
        $query = DB::table('customers as c')
            ->leftJoin('customer_loyalty as l', 'l.customer_id', '=', 'c.id')
            ->select('c.*', 'l.points', 'l.tier')
            ->orderBy('c.name')
            ->orderBy('c.id');

        if (empty($filters['include_merged'])) {
            $query->whereNull('c.merged_into_id');
        }
        $term = trim((string) ($filters['q'] ?? ''));
        if ($term !== '') {
            $digits = preg_replace('/\D+/', '', $term) ?? '';
            $query->where(function ($inner) use ($term, $digits): void {
                $inner->where('c.name', 'like', '%'.$term.'%')
                    ->orWhere('c.code', 'like', '%'.$term.'%')
                    ->orWhere('c.email', 'like', '%'.mb_strtolower($term).'%');
                if (strlen($digits) >= 3) {
                    $inner->orWhere('c.phone', 'like', '%'.$digits.'%');
                }
            });
        }
        if (! empty($filters['tier'])) {
            $filters['tier'] === 'none'
                ? $query->whereNull('l.tier')
                : $query->where('l.tier', $filters['tier']);
        }

        $groupRules = null;
        if (! empty($filters['group_id'])) {
            $segment = $this->groups->find((int) $filters['group_id']);
            $memberIds = $this->groups->staticMemberIds($segment);
            if ($memberIds !== null) {
                $query->whereIn('c.id', $memberIds === [] ? [0] : $memberIds);
            } else {
                $groupRules = $this->groups->rules($segment);
            }
        }

        $customers = $query->limit(self::MAX_ROWS)->get();
        $rows = $this->rows($customers->all(), $fullContact);

        return array_values(array_filter($rows, function (array $row) use ($filters, $groupRules): bool {
            if (! empty($filters['class']) && ! in_array($filters['class'], $row['classes'], true)) {
                return false;
            }
            if (! empty($filters['tag']) && ! in_array(mb_strtolower((string) $filters['tag']), $row['tags'], true)) {
                return false;
            }

            return $groupRules === null || $this->groups->matches($row, $groupRules);
        }));
    }

    /**
     * Tra cứu tại quầy (crm.lookup): chỉ khớp CHÍNH XÁC số điện thoại, email đã xác minh hoặc mã khách.
     * Hồ sơ đã hợp nhất được chuyển sang hồ sơ chính. Liên hệ luôn bị che.
     *
     * @return array<string, mixed>|null
     */
    public function lookup(string $contact): ?array
    {
        $contact = trim($contact);
        $phone = CustomerContact::normalizePhone($contact);
        $email = str_contains($contact, '@') ? CustomerContact::normalizeEmail($contact) : null;

        $query = DB::table('customers');
        if ($phone !== null && ! str_contains($contact, '@')) {
            $query->where('phone', $phone);
        } elseif ($email !== null) {
            $query->where('email', $email)->whereNotNull('email_verified_at');
        } else {
            $query->where('code', mb_strtoupper($contact));
        }
        $customer = $query->orderBy('id')->first();
        if (! $customer) {
            return null;
        }
        $customer = $this->resolveMerged($customer);
        $loyalty = DB::table('customer_loyalty')->where('customer_id', $customer->id)->first();
        $row = $this->rows([(object) ((array) $customer + ['points' => $loyalty->points ?? null, 'tier' => $loyalty->tier ?? null])], false)[0];

        return [
            'id' => $row['id'],
            'code' => $row['code'],
            'name' => $row['name'],
            'phone' => $row['phone'],
            'tier' => $row['tier'],
            'tier_label' => $row['tier_label'],
            'points' => $row['points'],
            'classes' => $row['classes'],
            'class_labels' => $row['class_labels'],
        ];
    }

    public function resolveMerged(object $customer): object
    {
        $seen = [];
        while (! empty($customer->merged_into_id) && ! isset($seen[$customer->id])) {
            $seen[$customer->id] = true;
            $next = DB::table('customers')->find($customer->merged_into_id);
            if (! $next) {
                break;
            }
            $customer = $next;
        }

        return $customer;
    }

    /**
     * @param  list<object>  $customers
     * @return list<array<string, mixed>>
     */
    public function rows(array $customers, bool $fullContact): array
    {
        $ids = array_map(fn (object $c): int => (int) $c->id, $customers);
        $stats = $this->insights->statsFor($ids);
        $vipMembers = $this->insights->vipGroupMembers($ids);
        $now = CarbonImmutable::now();
        $rows = [];
        foreach ($customers as $customer) {
            $id = (int) $customer->id;
            $tier = $customer->tier ?? null;
            $classes = $this->insights->classify($stats[$id], $tier, isset($vipMembers[$id]), $now);
            $tags = $this->decodeTags($customer->tags ?? null);
            $rows[] = [
                'id' => $id,
                'code' => (string) ($customer->code ?? ''),
                'name' => (string) $customer->name,
                'phone' => $fullContact ? (string) ($customer->phone ?? '') : CustomerContact::maskPhone($customer->phone ?? null),
                'email' => $fullContact ? (string) $customer->email : CustomerContact::maskEmail($customer->email ?? null),
                'email_verified' => ! empty($customer->email_verified_at),
                'tier' => $tier,
                'tier_label' => $this->insights->tierLabel($tier),
                'points' => $customer->points !== null ? (int) $customer->points : null,
                'tags' => $tags,
                'classes' => $classes,
                'class_labels' => array_map(fn (string $c): string => CustomerInsightService::CLASSES[$c], $classes),
                'orders_count' => $stats[$id]['orders_count'],
                'net_spend' => $stats[$id]['net_spend'],
                'last_at' => $stats[$id]['last_at'],
                'first_at' => $stats[$id]['first_at'],
                'marketing_email' => (bool) ($customer->marketing_email ?? false),
                'marketing_sms' => (bool) ($customer->marketing_sms ?? false),
                'merged_into_id' => $customer->merged_into_id !== null ? (int) $customer->merged_into_id : null,
                'created_at' => (string) $customer->created_at,
            ];
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    public function decodeTags(mixed $raw): array
    {
        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($decoded) ? array_values(array_map(fn ($tag): string => mb_strtolower((string) $tag), $decoded)) : [];
    }

    /**
     * @return list<string>
     */
    public function tierOptions(): array
    {
        return DB::table('customer_loyalty')->whereNotNull('tier')->distinct()->orderBy('tier')->pluck('tier')
            ->merge(DB::table('membership_tiers')->pluck('code'))
            ->unique()->values()->all();
    }
}
