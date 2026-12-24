<?php

namespace App\Domains\System\Services\F03_Notification;

use App\Domains\Operations\Services\C01_Kds\KdsBoardService;
use App\Domains\Pos\Services\B04_Payment\PaymentCollectionService;
use App\Support\OrderLedger;
use App\Support\TableGroup;
use App\Support\VnDate;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What happens while the shop is serving: orders, guests calling, drinks, payments and bookings (F03.01–F03.06, F03.10).
 */
final class ServiceNotices
{
    use WritesNotices;

    /**
     * Kinds open() lists completely: something it no longer lists has been dealt with.
     */
    public const OPEN_EVENTS = ['order.new', 'guest.call', 'guest.bill', 'kitchen.ready', 'kitchen.problem', 'booking.new'];

    private const RECENT_HOURS = 2;

    /**
     * How long the warehouse is told that the bar ran out of something.
     */
    private const MISSING_STOCK_HOURS = 24;

    public function __construct(private readonly KdsBoardService $kitchen) {}

    /**
     * Everything still waiting for someone, source by source: the kinds a source lists completely, and its list. The
     * scanner reads each one on its own, so a source that fails does not silence the others.
     *
     * @return array<string, array{0: list<string>, 1: Closure(): list<Notice>}>
     */
    public function open(): array
    {
        // Read once, by the first source that needs it: a failure here belongs to that source, not to the whole scan.
        $known = null;
        $openOrderIds = function () use (&$known): array {
            return $known ??= DB::table('orders')->where('status', 'open')->pluck('id')->all();
        };

        return [
            'đơn mới' => [['order.new'], fn (): array => $this->ordersToConfirm($openOrderIds())],
            'khách gọi' => [['guest.call', 'guest.bill'], fn (): array => $this->guestCalls()],
            'món pha xong' => [['kitchen.ready'], fn (): array => $this->readyItems($openOrderIds())],
            'sự cố quầy pha' => [['kitchen.problem'], fn (): array => [...$this->kitchenProblems($openOrderIds()), ...$this->missingIngredients()]],
            'đặt bàn' => [['booking.new'], fn (): array => $this->bookings()],
        ];
    }

    /**
     * What has just happened and leaves nothing to do, source by source.
     *
     * @return array<string, Closure(): list<Notice>>
     */
    public function happened(): array
    {
        return ['món bị hủy' => fn (): array => $this->cancelledItems(), 'thanh toán' => fn (): array => $this->payments()];
    }

    /**
     * @param  list<int>  $openOrderIds
     * @return list<Notice>
     */
    private function ordersToConfirm(array $openOrderIds): array
    {
        $rounds = $this->withPlace(DB::table('order_batches as b')->join('orders as o', 'o.id', '=', 'b.order_id'))
            ->whereIntegerInRaw('b.order_id', $openOrderIds)->where('b.status', 'pending')->orderBy('b.id')
            ->get(['b.id', 'b.source', 'b.created_at', ...self::PLACE]);
        $totals = DB::table('order_items')->whereIn('order_batch_id', $rounds->pluck('id'))->groupBy('order_batch_id')
            ->selectRaw('order_batch_id, SUM(quantity) as quantity, SUM(line_total) as amount')->get()->keyBy('order_batch_id');

        return $rounds->map(fn (object $round): Notice => new Notice(
            event: 'order.new',
            key: 'order.new:'.$round->id,
            title: ($round->source === 'web' ? 'Đơn đặt online: ' : 'Đơn mới: ').$this->place($round),
            message: (int) ($totals[$round->id]->quantity ?? 0).' món · '.$this->vnd((int) ($totals[$round->id]->amount ?? 0)).' · chờ xác nhận',
            link: fn (NotificationRecipient $person): ?string => $person->opens('dashboard') ? $this->to('staff.dashboard') : null,
            level: 'warning',
            at: $round->created_at,
            branchId: $round->branch_id,
        ))->all();
    }

    /**
     * @return list<Notice>
     */
    private function guestCalls(): array
    {
        $calls = DB::table('service_requests as r')->join('cafe_tables as t', 't.id', '=', 'r.cafe_table_id')
            ->where('r.status', 'open')->orderBy('r.id')
            ->get(['r.id', 'r.type', 'r.table_session_id', 'r.created_at', 't.id as table_id', 't.name as table_name', 't.branch_id']);
        $orders = DB::table('orders')->whereIn('table_session_id', $calls->pluck('table_session_id')->filter())
            ->where('status', 'open')->get()->keyBy('table_session_id');

        return $calls->map(function (object $call) use ($orders): Notice {
            $wantsBill = $call->type === 'request_bill';
            $order = $wantsBill ? $orders->get((int) $call->table_session_id) : null;

            return new Notice(
                event: $wantsBill ? 'guest.bill' : 'guest.call',
                key: 'guest:'.$call->id,
                title: TableGroup::label($call->table_name).($wantsBill ? ' muốn thanh toán' : ' gọi nhân viên'),
                message: $order ? 'Còn phải thu '.$this->vnd((int) OrderLedger::summary($order)['outstanding']) : 'Khách bấm gọi từ mã QR trên bàn',
                link: fn (NotificationRecipient $person): ?string => match (true) {
                    $order !== null => $this->orderPage($person, (int) $order->id),
                    $person->opens('dashboard') => $this->to('staff.dashboard'),
                    default => $this->to('b02.tables.show', $call->table_id),
                },
                level: 'warning',
                at: $call->created_at,
                branchId: $call->branch_id,
            );
        })->all();
    }

    /**
     * One notice per order, not per drink: more drinks joining it make it unread again.
     *
     * @param  list<int>  $openOrderIds
     * @return list<Notice>
     */
    private function readyItems(array $openOrderIds): array
    {
        return $this->withPlace($this->confirmedItems())
            ->whereIntegerInRaw('b.order_id', $openOrderIds)->where('i.status', 'ready')->orderBy('i.id')
            ->get(['i.id', 'i.name_snapshot', 'i.quantity', 'i.ready_at', ...self::PLACE])
            ->groupBy('order_id')
            ->map(fn (Collection $items): Notice => new Notice(
                event: 'kitchen.ready',
                key: 'kitchen.ready:'.$items[0]->order_id,
                title: $this->place($items[0]).': '.$items->sum('quantity').' món đã pha xong',
                message: $this->listed($items->map(fn (object $item): string => $item->quantity.' × '.$item->name_snapshot)->all()),
                link: fn (NotificationRecipient $person): ?string => $this->kitchenOrOrder($person, (int) $items[0]->order_id),
                level: 'success',
                at: $items->max('ready_at'),
                branchId: $items[0]->branch_id,
                items: $items->pluck('id')->all(),
            ))->values()->all();
    }

    /**
     * Drinks the bar cannot make, until a manager has decided what to do about them.
     *
     * @param  list<int>  $openOrderIds
     * @return list<Notice>
     */
    private function kitchenProblems(array $openOrderIds): array
    {
        $items = $this->withPlace($this->confirmedItems())
            ->whereIntegerInRaw('b.order_id', $openOrderIds)->whereIn('i.status', ['pending', 'preparing'])
            ->get(['i.id', 'i.name_snapshot', 'i.quantity', ...self::PLACE])->keyBy('id');

        return collect($this->kitchen->openIssues($items->keys()->all()))->map(fn (object $issue, int $itemId): Notice => new Notice(
            event: 'kitchen.problem',
            key: 'kitchen.problem:'.$issue->id,
            title: $issue->event_type === 'out_of_stock' ? 'Pha chế báo hết nguyên liệu' : 'Pha chế báo không thể làm món',
            message: $items[$itemId]->quantity.' × '.$items[$itemId]->name_snapshot.' · '.$this->place($items[$itemId]).': '.$issue->reason,
            link: fn (NotificationRecipient $person): ?string => $person->can('kitchen.operate', 'kitchen.serve') ? $this->to('c01.index') : null,
            level: 'danger',
            at: $issue->created_at,
            doneBy: $issue->actor_id,
            branchId: $items[$itemId]->branch_id,
        ))->values()->all();
    }

    /**
     * The same reports for the warehouse, who still has something to buy after the manager has settled the order.
     *
     * @return list<Notice>
     */
    private function missingIngredients(): array
    {
        return $this->newest(DB::table('kitchen_events as e'), 'kitchen_events', 'e')->join('order_items as i', 'i.id', '=', 'e.order_item_id')
            ->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')->join('orders as o', 'o.id', '=', 'b.order_id')
            ->where('e.event_type', 'out_of_stock')->where('e.created_at', '>=', now()->subHours(self::MISSING_STOCK_HOURS))->orderBy('e.id')
            ->get(['e.id', 'e.reason', 'e.actor_id', 'e.created_at', 'i.name_snapshot', 'o.branch_id'])
            ->map(fn (object $report): Notice => new Notice(
                event: 'kitchen.problem',
                key: 'kitchen.problem:stock:'.$report->id,
                title: 'Pha chế báo hết nguyên liệu',
                message: $report->name_snapshot.': '.$report->reason,
                link: fn (NotificationRecipient $person): ?string => ! $person->can('kitchen.operate', 'kitchen.serve') && $person->can('inventory.view', 'inventory.cost_view') ? $this->to('c04.index') : null,
                level: 'warning',
                at: $report->created_at,
                doneBy: $report->actor_id,
                branchId: $report->branch_id,
            ))->all();
    }

    /**
     * @return list<Notice>
     */
    private function cancelledItems(): array
    {
        return $this->newest($this->withPlace($this->confirmedItems()), 'order_items', 'i')
            ->where('i.status', 'cancelled')->where('i.cancelled_at', '>=', now()->subHours(self::RECENT_HOURS))->orderBy('i.id')
            ->get(['i.id', 'i.name_snapshot', 'i.quantity', 'i.cancel_reason', 'i.cancelled_by', 'i.cancelled_at', ...self::PLACE])
            ->map(fn (object $item): Notice => new Notice(
                event: 'item.cancelled',
                key: 'item.cancelled:'.$item->id,
                title: 'Món bị hủy: '.$item->quantity.' × '.$item->name_snapshot,
                message: $this->place($item).($item->cancel_reason ? ' · Lý do: '.$item->cancel_reason : ''),
                link: fn (NotificationRecipient $person): ?string => $this->kitchenOrOrder($person, (int) $item->order_id),
                level: 'danger',
                at: $item->cancelled_at,
                doneBy: $item->cancelled_by,
                branchId: $item->branch_id,
            ))->all();
    }

    /**
     * @return list<Notice>
     */
    private function payments(): array
    {
        return $this->withPlace(DB::table('payments as p')->join('orders as o', 'o.id', '=', 'p.order_id'))
            ->where('p.status', 'succeeded')->where('p.created_at', '>=', now()->subHours(self::RECENT_HOURS))->orderBy('p.id')
            ->get(['p.id', 'p.amount', 'p.method', 'p.user_id', 'p.created_at', 'o.order_code', ...self::PLACE])
            ->map(fn (object $payment): Notice => new Notice(
                event: 'payment.received',
                key: 'payment.received:'.$payment->id,
                title: $this->place($payment).' đã trả '.$this->vnd((int) $payment->amount),
                message: (PaymentCollectionService::METHOD_LABELS[$payment->method] ?? 'Đã ghi nhận').($payment->order_code ? ' · Đơn '.$payment->order_code : ''),
                link: fn (NotificationRecipient $person): ?string => $this->orderPage($person, (int) $payment->order_id),
                level: 'success',
                at: $payment->created_at,
                doneBy: $payment->user_id,
                branchId: $payment->branch_id,
            ))->all();
    }

    /**
     * @return list<Notice>
     */
    private function bookings(): array
    {
        return DB::table('reservations')->where('status', 'pending')->where('reserved_at', '>=', now()->startOfDay())->orderBy('id')
            ->get(['id', 'name', 'guests', 'reserved_at', 'created_at', 'branch_id'])
            ->map(fn (object $booking): Notice => new Notice(
                event: 'booking.new',
                key: 'booking.new:'.$booking->id,
                title: 'Đặt bàn mới: '.$booking->name,
                message: $booking->guests.' khách · '.VnDate::show($booking->reserved_at).' · chờ xác nhận',
                link: fn (): string => $this->to('c07.index', ['date' => substr((string) $booking->reserved_at, 0, 10)]),
                level: 'warning',
                at: $booking->created_at,
                branchId: $booking->branch_id,
            ))->all();
    }

    /**
     * Drinks the kitchen has been told to make.
     */
    private function confirmedItems(): Builder
    {
        return DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->join('orders as o', 'o.id', '=', 'b.order_id')->where('b.status', 'confirmed');
    }

    private function kitchenOrOrder(NotificationRecipient $person, int $orderId): ?string
    {
        return $person->can('kitchen.operate', 'kitchen.serve') ? $this->to('c01.index') : $this->orderPage($person, $orderId);
    }
}
