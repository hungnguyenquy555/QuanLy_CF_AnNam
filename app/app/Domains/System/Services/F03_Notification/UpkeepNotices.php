<?php

namespace App\Domains\System\Services\F03_Notification;

use App\Domains\Management\Services\D10_Debt\DebtReportService;
use App\Domains\Management\Services\D11_Asset\MaintenanceService;
use App\Domains\Operations\Services\C04_Inventory\StockQueryService;
use App\Support\Stock;
use App\Support\VnDate;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * What builds up day by day: stock running low or going off, debts falling due, equipment to look after
 * (F03.08, F03.09, F03.12, D11.13). Each kind is one notification that lists everything, not one per item.
 */
final class UpkeepNotices
{
    use WritesNotices;

    /**
     * Kinds open() lists completely: something it no longer lists has been dealt with.
     */
    public const OPEN_EVENTS = ['stock.low', 'stock.expiry', 'debt.due', 'asset.maintenance'];

    public function __construct(
        private readonly StockQueryService $stock,
        private readonly DebtReportService $debts,
        private readonly MaintenanceService $maintenance,
    ) {}

    /**
     * Everything still waiting for someone, source by source: the kinds a source lists completely, and its list. The
     * scanner reads each one on its own, so a source that fails does not silence the others.
     *
     * @return array<string, array{0: list<string>, 1: Closure(): list<Notice>}>
     */
    public function open(): array
    {
        return [
            'kho' => [['stock.low', 'stock.expiry'], function (): array {
                $stock = $this->stock->alerts();

                return array_values(array_filter([$this->lowStock($stock['low']->all()), $this->expiringLots($stock['expired']->all(), $stock['expiring']->all())]));
            }],
            'công nợ' => [['debt.due'], fn (): array => array_values(array_filter([$this->dueDebts()]))],
            'bảo trì thiết bị' => [['asset.maintenance'], fn (): array => array_values(array_filter([$this->dueMaintenance()]))],
        ];
    }

    /**
     * Ingredients under their warning level, plus those without one that ran out and stop a drink from being sold.
     *
     * @param  list<array<string, mixed>>  $low
     */
    private function lowStock(array $low): ?Notice
    {
        $lines = [];
        foreach ($low as $row) {
            $place = $row['warehouse_id'] !== null ? ' ở '.$row['scope'] : '';
            $lines[$row['ingredient_id'].':'.$row['warehouse_id']] = $row['name'].$place.' (còn '.Stock::format(max(0, (int) $row['quantity_milli'])).' '.$row['unit'].')';
        }
        $ranOut = DB::table('ingredients as i')->where('i.active', true)->where('i.low_stock_milli', '<=', 0)->whereRaw('i.stock_milli - i.reserved_milli <= 0')
            ->whereExists(fn ($query) => $query->from('product_recipes as r')->join('products as p', 'p.id', '=', 'r.product_id')
                ->whereColumn('r.ingredient_id', 'i.id')->where('p.available', true))
            ->orderBy('i.name')->pluck('i.name', 'i.id');
        foreach ($ranOut as $id => $name) {
            $lines[$id.':'] = $name.' (đã hết)';
        }

        return $this->digest('stock.low', count($lines).' nguyên liệu sắp hết hoặc đã hết', $lines, 'warning', $this->stockPage());
    }

    /**
     * @param  list<object>  $expired
     * @param  list<object>  $expiring
     */
    private function expiringLots(array $expired, array $expiring): ?Notice
    {
        $lines = [];
        foreach ($expired as $lot) {
            $lines['expired:'.$lot->id] = $lot->ingredient_name.' (hết hạn '.VnDate::show($lot->expires_on).')';
        }
        foreach ($expiring as $lot) {
            $lines['expiring:'.$lot->id] = $lot->ingredient_name.' (hạn '.VnDate::show($lot->expires_on).')';
        }
        $title = $this->both(count($expired), 'lô nguyên liệu đã hết hạn', count($expiring), 'lô sắp hết hạn');

        return $this->digest('stock.expiry', $title, $lines, $expired !== [] ? 'danger' : 'warning', $this->stockPage());
    }

    private function dueDebts(): ?Notice
    {
        $alerts = $this->debts->alerts();
        $lines = [];
        foreach ([...$alerts['overdue'], ...$alerts['due_soon']] as $debt) {
            $isOverdue = $debt['overdue_days'] > 0;
            $lines[($isOverdue ? 'overdue:' : 'due:').$debt['source'].':'.($debt['debt_id'] ?? $debt['supplier_id'].':'.$debt['document'])] =
                ($debt['kind'] === 'receivable' ? 'Thu ' : 'Trả ').$debt['party'].' '.$this->vnd((int) $debt['remaining'])
                .($isOverdue ? ' (quá hạn '.$debt['overdue_days'].' ngày)' : ($debt['days_to_due'] === 0 ? ' (hôm nay)' : ' (còn '.$debt['days_to_due'].' ngày)'));
        }
        $title = $this->both(count($alerts['overdue']), 'khoản nợ quá hạn', count($alerts['due_soon']), 'khoản nợ sắp đến hạn');

        return $this->digest('debt.due', $title, $lines, $alerts['overdue'] !== [] ? 'danger' : 'warning',
            fn (NotificationRecipient $person): ?string => $person->can('debts.manage') ? $this->to('d10.index') : null);
    }

    private function dueMaintenance(): ?Notice
    {
        $alerts = $this->maintenance->alerts();
        $lines = [];
        foreach ([...$alerts['overdue'], ...$alerts['due_soon']] as $task) {
            $lines[($task['days_to_due'] < 0 ? 'overdue:' : 'due:').$task['maintenance_id']] = $task['asset_name'].': '.mb_strtolower($task['kind_label']).' '.VnDate::show($task['scheduled_on']);
        }
        $title = $this->both(count($alerts['overdue']), 'việc bảo trì quá hạn', count($alerts['due_soon']), 'việc bảo trì sắp đến lịch');

        return $this->digest('asset.maintenance', $title, $lines, 'warning',
            fn (NotificationRecipient $person): ?string => $person->can('assets.manage', 'finance.manage') ? $this->to('d11.index') : null);
    }

    /**
     * @param  array<int|string, string>  $lines  by what they are about, so a new one can be told from a changed one
     */
    private function digest(string $event, string $title, array $lines, string $level, Closure $link): ?Notice
    {
        return $lines === [] ? null : new Notice(
            event: $event, key: $event, title: $title, message: $this->listed(array_values($lines)), link: $link, level: $level, items: array_keys($lines),
        );
    }

    private function both(int $late, string $lateLabel, int $soon, string $soonLabel): string
    {
        return implode(', ', array_filter([$late > 0 ? $late.' '.$lateLabel : null, $soon > 0 ? $soon.' '.$soonLabel : null]));
    }

    private function stockPage(): Closure
    {
        return fn (NotificationRecipient $person): ?string => $person->can('inventory.view', 'inventory.cost_view') ? $this->to('c04.index') : null;
    }
}
