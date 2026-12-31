<?php

namespace App\Domains\System\Services\F10_Ai;

use App\Domains\Management\Services\D12_Dashboard\DashboardService;
use App\Domains\Shared\AuditService;
use App\Domains\Shared\InventoryService;
use App\Domains\Shared\MoneyService;
use App\Domains\System\Services\F03_Notification\NotificationInbox;
use App\Models\User;
use App\Support\ShopSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * F10 — End-of-day operational brief & restock assistant (PR 3).
 *
 * - Always computes exact integer VND figures and stock math deterministically in PHP (BR-02, BR-03).
 * - Works 100% offline with rules; optionally asks Gemini API for concise Vietnamese commentary.
 * - Never sends customer PII to Gemini.
 * - Respects server-side cost/profit RBAC: managers never see owner-generated finance figures.
 */
final class EndOfDayBriefService
{
    public function __construct(
        private readonly DashboardService $dashboard,
        private readonly GeminiAssistantClient $gemini,
        private readonly NotificationInbox $inbox,
    ) {}

    public static function canView(?object $user = null): bool
    {
        return DashboardService::canView($user);
    }

    public static function canViewCost(?object $user = null): bool
    {
        return DashboardService::canViewCost($user);
    }

    /**
     * Collect deterministic operational facts for one business day with zero customer PII.
     *
     * @return array<string, mixed>
     */
    public function collectFacts(CarbonImmutable $date, User $actor): array
    {
        $dateStr = $date->toDateString();
        $canViewCost = self::canViewCost($actor);

        $dash = $this->dashboard->build([
            'from' => $date->startOfDay(),
            'to' => $date->endOfDay(),
            'channel' => null,
            'branch_id' => null,
            'product_sort' => 'revenue',
        ], $actor, $date->endOfDay());

        $shifts = DB::table('cash_shifts')
            ->whereBetween('opened_at', [$date->startOfDay()->toDateTimeString(), $date->endOfDay()->toDateTimeString()])
            ->orderBy('id')
            ->get(['id', 'register_name', 'status', 'difference']);

        $mismatchedShifts = [];
        $openShifts = 0;
        $closedShifts = 0;
        foreach ($shifts as $shift) {
            if ($shift->status === 'open') {
                $openShifts++;
            } else {
                $closedShifts++;
                $diff = (int) ($shift->difference ?? 0);
                if ($diff !== 0) {
                    $mismatchedShifts[] = [
                        'id' => (int) $shift->id,
                        'register_name' => (string) ($shift->register_name ?: 'Két'),
                        'difference' => $diff,
                    ];
                }
            }
        }

        $openAttendanceCount = (int) DB::table('attendance_records')
            ->where('work_date', $dateStr)
            ->whereNull('check_out_at')
            ->count();

        $topProducts = array_map(fn (array $row): array => [
            'name' => (string) $row['name'],
            'quantity' => (int) $row['quantity'],
            'revenue' => (int) $row['revenue'],
        ], array_slice($dash['top_products'] ?? [], 0, 5));

        $slowProducts = array_map(fn (array $row): array => [
            'name' => (string) $row['name'],
            'quantity' => (int) $row['quantity'],
        ], array_slice($dash['slow_products'] ?? [], 0, 5));

        $paymentMethods = array_map(fn (array $row): array => [
            'method' => (string) ($row['label'] ?? $row['method'] ?? ''),
            'amount' => (int) ($row['net'] ?? $row['amount'] ?? 0),
        ], $dash['payment_methods']['methods'] ?? $dash['payment_methods'] ?? []);

        $stockAlerts = $dash['live']['stock_alerts'] ?? [];
        $facts = [
            'date' => $dateStr,
            'shop_name' => (string) ShopSettings::get('shop_name'),
            'can_view_cost' => $canViewCost,
            'sales' => [
                'net_revenue' => (int) ($dash['kpis']['net_revenue'] ?? 0),
                'completed_orders' => (int) ($dash['kpis']['completed_orders'] ?? 0),
                'items_sold' => (int) ($dash['kpis']['items_sold'] ?? 0),
                'average_order' => (int) ($dash['kpis']['average_order'] ?? 0),
                'cancelled_items' => (int) ($dash['orders_by_status']['cancelled_items'] ?? 0),
            ],
            'payment_methods' => array_values($paymentMethods),
            'top_products' => array_values($topProducts),
            'slow_products' => array_values($slowProducts),
            'shifts' => [
                'open_count' => $openShifts,
                'closed_count' => $closedShifts,
                'mismatched' => $mismatchedShifts,
            ],
            'open_attendance_count' => $openAttendanceCount,
            'restock_suggestions' => $this->restockSuggestions($date),
            'stock_alerts' => [
                'low_count' => count($stockAlerts['low'] ?? []),
                'expired_count' => count($stockAlerts['expired'] ?? []),
                'expiring_count' => count($stockAlerts['expiring'] ?? []),
            ],
            'anomalies' => array_map(fn (array $row): array => [
                'level' => (string) ($row['level'] ?? 'info'),
                'title' => (string) ($row['title'] ?? ''),
            ], $dash['anomalies'] ?? []),
        ];

        if ($canViewCost && isset($dash['finance'])) {
            $facts['finance'] = [
                'cogs' => (int) ($dash['finance']['cogs'] ?? 0),
                'operating_expenses' => (int) ($dash['finance']['expenses']['operating_total'] ?? 0),
                'waste' => (int) ($dash['finance']['expenses']['waste'] ?? 0),
                'gross_profit' => (int) ($dash['finance']['profit']['gross_profit'] ?? 0),
                'operating_profit' => (int) ($dash['finance']['profit']['operating_profit'] ?? 0),
                'balances_total' => (int) ($dash['finance']['balances']['total'] ?? 0),
                'overdue_debts_count' => (int) ($dash['finance']['debts']['overdue_count'] ?? 0),
                'overdue_debts_total' => (int) ($dash['finance']['debts']['overdue_total'] ?? 0),
            ];
        }

        return $facts;
    }

    /**
     * Format a deterministic Vietnamese end-of-day brief (copy-ready for Zalo).
     *
     * @param  array<string, mixed>  $facts
     */
    public function formatOfflineBrief(array $facts): string
    {
        $dateLabel = CarbonImmutable::parse((string) $facts['date'])->format('d/m/Y');
        $sales = $facts['sales'];
        $lines = [
            'Báo cáo cuối ngày '.$dateLabel.' · '.$facts['shop_name'],
            '- Doanh thu thuần: '.MoneyService::formatVnd((int) $sales['net_revenue'])
                .' ('.$sales['completed_orders'].' đơn hoàn tất, '.$sales['items_sold'].' món).',
        ];

        if (! empty($facts['top_products'])) {
            $top = array_map(
                fn (array $p): string => $p['name'].' ('.$p['quantity'].')',
                array_slice($facts['top_products'], 0, 3)
            );
            $lines[] = '- Bán chạy nhất: '.implode(', ', $top).'.';
        }

        if (isset($facts['finance'])) {
            $fin = $facts['finance'];
            $lines[] = '- Lãi gộp: '.MoneyService::formatVnd((int) $fin['gross_profit'])
                .' · Lãi hoạt động: '.MoneyService::formatVnd((int) $fin['operating_profit'])
                .' (chi phí '.MoneyService::formatVnd((int) $fin['operating_expenses']).', hao hụt '.MoneyService::formatVnd((int) $fin['waste']).').';
            $lines[] = '- Tổng quỹ hiện có: '.MoneyService::formatVnd((int) $fin['balances_total'])
                .($fin['overdue_debts_count'] > 0
                    ? ' · Nợ quá hạn: '.$fin['overdue_debts_count'].' khoản ('.MoneyService::formatVnd((int) $fin['overdue_debts_total']).').'
                    : ' · Không có công nợ quá hạn.');
        }

        $shiftInfo = $facts['shifts'];
        if ($shiftInfo['open_count'] > 0) {
            $lines[] = '- Lưu ý ca két: còn '.$shiftInfo['open_count'].' ca chưa chốt.';
        }
        if (! empty($shiftInfo['mismatched'])) {
            $mismatchText = array_map(
                fn (array $s): string => $s['register_name'].' #'.$s['id'].' ('.($s['difference'] > 0 ? 'thừa ' : 'thiếu ').MoneyService::formatVnd(abs((int) $s['difference'])).')',
                $shiftInfo['mismatched']
            );
            $lines[] = '- Lệch két: '.implode('; ', $mismatchText).'.';
        }
        if (($facts['open_attendance_count'] ?? 0) > 0) {
            $lines[] = '- Chấm công: còn '.$facts['open_attendance_count'].' lượt chưa bấm ra ca.';
        }

        if (! empty($facts['restock_suggestions'])) {
            $buy = array_map(
                fn (array $r): string => $r['name'].' (mua thêm ~'.$r['suggested_buy'].' '.$r['unit'].')',
                array_slice($facts['restock_suggestions'], 0, 5)
            );
            $lines[] = '- Gợi ý nhập sáng mai: '.implode(', ', $buy).'.';
        } else {
            $lines[] = '- Kho nguyên liệu: chưa có mục nào cần nhập gấp.';
        }

        return implode("\n", $lines);
    }

    /**
     * Generate, persist and audit one end-of-day brief (Gemini if enabled & requested, else offline rules).
     *
     * @return array{id: int, source: string, output: string, offline_brief: string, warning: string|null, facts: array<string, mixed>}
     */
    public function generate(CarbonImmutable $date, User $actor, bool $useGemini = true, ?string $question = null): array
    {
        $facts = $this->collectFacts($date, $actor);
        $offlineBrief = $this->formatOfflineBrief($facts);
        $question = $question !== null && trim($question) !== '' ? trim($question) : null;

        $source = 'rules';
        $output = $offlineBrief;
        $warning = null;

        if ($useGemini && GeminiAssistantClient::enabled()) {
            $res = $this->gemini->analyzeEndOfDay($facts, $offlineBrief, $question);
            if ($res['ok'] && $res['text'] !== null) {
                $source = 'gemini';
                $output = $res['text'];
            } else {
                $source = 'rules_fallback';
                $warning = $res['error'];
            }
        }

        $now = now();
        $insightId = (int) DB::table('ai_insights')->insertGetId([
            'kind' => $question !== null ? 'daily_qa' : 'daily_summary',
            'input_summary' => (string) json_encode($facts, JSON_UNESCAPED_UNICODE),
            'output' => $output,
            'source' => $source,
            'created_by' => (int) $actor->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        AuditService::record(
            action: 'f10.ai_brief_generated',
            subjectType: 'ai_insight',
            subjectId: $insightId,
            details: [
                'date' => $date->toDateString(),
                'source' => $source,
                'has_question' => $question !== null,
            ],
            actorId: (int) $actor->id,
        );

        return [
            'id' => $insightId,
            'source' => $source,
            'output' => $output,
            'offline_brief' => $offlineBrief,
            'warning' => $warning,
            'facts' => $facts,
        ];
    }

    /**
     * @return Collection<int, object>
     */
    public function recentInsights(int $limit = 15, bool $canViewCost = false): Collection
    {
        return DB::table('ai_insights as a')
            ->join('users as u', 'u.id', '=', 'a.created_by')
            ->whereIn('a.kind', ['daily_summary', 'daily_qa'])
            ->when(! $canViewCost, fn ($q) => $q->where('a.input_summary', 'not like', '%"can_view_cost":true%'))
            ->orderByDesc('a.id')
            ->limit($limit)
            ->get(['a.id', 'a.kind', 'a.source', 'a.output', 'a.input_summary', 'a.created_at', 'u.name as creator_name'])
            ->map(function (object $row): object {
                $decoded = json_decode((string) $row->input_summary, true);
                $row->report_date = is_array($decoded) ? ($decoded['date'] ?? null) : null;

                return $row;
            });
    }

    /**
     * Run once daily by the scheduler (`cafe:daily-brief --notify`) with idempotency per date.
     *
     * @return array{skipped: bool, reason?: string, insight_id?: int, source?: string, notified?: int}
     */
    public function runScheduledBrief(?CarbonImmutable $date = null, bool $notify = false): array
    {
        $date ??= CarbonImmutable::now();
        $dateStr = $date->toDateString();

        $owners = User::query()->where('role', 'owner')->where('active', true)->orderBy('id')->get();
        if ($owners->isEmpty()) {
            return ['skipped' => true, 'reason' => 'no_owner'];
        }

        $alreadyExists = DB::table('ai_insights')
            ->where('kind', 'daily_summary')
            ->where('input_summary', 'like', '%"date":"'.$dateStr.'"%')
            ->exists();
        if ($alreadyExists) {
            return ['skipped' => true, 'reason' => 'already_generated'];
        }

        $owner = $owners->first();
        $result = $this->generate($date, $owner, useGemini: true);

        $notified = 0;
        if ($notify) {
            $ownerIds = $owners->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();
            $this->inbox->send(
                $ownerIds,
                'Báo cáo cuối ngày '.$date->format('d/m/Y'),
                mb_substr($result['output'], 0, 240),
                'info',
                '/sys/f10?date='.$dateStr,
            );
            $notified = count($ownerIds);
        }

        return [
            'skipped' => false,
            'insight_id' => $result['id'],
            'source' => $result['source'],
            'notified' => $notified,
        ];
    }

    /**
     * Deterministic restock predictions using low-stock thresholds and 7-day average consumption.
     *
     * @return list<array{name: string, unit: string, available: string, daily_avg: string, suggested_buy: string, suggested_buy_milli: int, reason: string}>
     */
    private function restockSuggestions(CarbonImmutable $date): array
    {
        $ingredients = DB::table('ingredients')
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'unit', 'stock_milli', 'reserved_milli', 'low_stock_milli']);

        if ($ingredients->isEmpty()) {
            return [];
        }

        $consumedByIng = DB::table('stock_movements')
            ->whereIn('type', ['consume', 'reprepare'])
            ->whereBetween('created_at', [
                $date->subDays(6)->startOfDay()->toDateTimeString(),
                $date->endOfDay()->toDateTimeString(),
            ])
            ->groupBy('ingredient_id')
            ->selectRaw('ingredient_id, SUM(ABS(change_milli)) as total_milli')
            ->pluck('total_milli', 'ingredient_id');

        $suggestions = [];
        foreach ($ingredients as $ing) {
            $availableMilli = max(0, (int) $ing->stock_milli - (int) $ing->reserved_milli);
            $lowMilli = max(0, (int) $ing->low_stock_milli);
            $consumed7d = max(0, (int) ($consumedByIng[$ing->id] ?? 0));
            $dailyAvgMilli = intdiv($consumed7d, 7);

            $isLow = $lowMilli > 0 && $availableMilli <= $lowMilli;
            $isRunningOut = $dailyAvgMilli > 0 && $availableMilli < $dailyAvgMilli * 2;
            if (! $isLow && ! $isRunningOut) {
                continue;
            }

            $targetMilli = max($lowMilli * 2, $dailyAvgMilli * 5);
            $buyMilli = max(0, $targetMilli - $availableMilli);
            if ($buyMilli <= 0) {
                continue;
            }

            $suggestions[] = [
                'name' => (string) $ing->name,
                'unit' => (string) $ing->unit,
                'available' => InventoryService::format($availableMilli),
                'daily_avg' => InventoryService::format($dailyAvgMilli),
                'suggested_buy' => InventoryService::format($buyMilli),
                'suggested_buy_milli' => $buyMilli,
                'reason' => $isLow ? 'Chạm ngưỡng tồn tối thiểu' : 'Dưới 2 ngày tiêu hao',
            ];
        }

        usort($suggestions, fn (array $a, array $b): int => $b['suggested_buy_milli'] <=> $a['suggested_buy_milli']);

        return array_slice($suggestions, 0, 10);
    }
}
