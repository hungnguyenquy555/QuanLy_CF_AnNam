<?php

namespace App\Domains\System\Controllers;

use App\Domains\Operations\Services\C04_Inventory\StockQueryService;
use App\Domains\Shared\DomainController;
use App\Domains\Shared\RbacService;
use App\Domains\System\Services\F03_Notification\NotificationInbox;
use App\Domains\System\Services\F03_Notification\NotificationScanner;
use App\Domains\System\Services\F03_Notification\NotificationTypes;
use App\Models\User;
use App\Support\ShopSettings;
use App\Support\StaffRoles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\NullSessionHandler;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * F03 — Thông báo trên web: chuông và trang thông báo của từng người, phần cài đặt của chủ quán.
 */
class F03_NotificationController extends DomainController
{
    private const BELL_SIZE = 8;

    public function __construct(
        private readonly NotificationInbox $inbox,
        private readonly NotificationScanner $scanner,
    ) {}

    public function index(Request $request): View
    {
        $filters = $request->validate(['show' => 'nullable|in:unread,all']);
        rescue(fn () => $this->scanner->scanIfDue());
        $userId = (int) Auth::id();
        $unreadCount = $this->inbox->unreadCount($userId);
        $onlyUnread = ($filters['show'] ?? ($unreadCount > 0 ? 'unread' : 'all')) === 'unread';

        return view('system.f03.index', [
            'notifications' => $this->inbox->page($userId, $onlyUnread),
            'unreadCount' => $unreadCount,
            'onlyUnread' => $onlyUnread,
            'isOwner' => $this->isOwner(),
        ]);
    }

    /**
     * What the bell shows, asked for every few seconds by every open page.
     *
     * The session is not written back: a page left open must not keep someone signed in, and must not overwrite what a
     * form sent at the same moment has just stored.
     */
    public function feed(Request $request): JsonResponse
    {
        $session = $request->session();
        $storage = $session->getHandler();
        $session->setHandler(new NullSessionHandler);
        app()->terminating(fn () => $session->setHandler($storage));

        rescue(fn () => $this->scanner->scanIfDue());
        $userId = (int) Auth::id();

        return response()->json([
            'unread' => $this->inbox->unreadCount($userId),
            'latest' => $this->inbox->latest($userId, self::BELL_SIZE)->map(fn (object $notification): array => [
                ...(array) $notification, 'open_url' => route('f03.open', $notification->id, absolute: false),
            ]),
        ]);
    }

    public function open(int $id): RedirectResponse
    {
        return redirect($this->inbox->open((int) Auth::id(), $id) ?? route('f03.index', absolute: false));
    }

    public function readAll(): RedirectResponse
    {
        $this->inbox->markAllRead((int) Auth::id());

        return redirect()->route('f03.index', ['show' => 'all'])->with('success', 'Đã đánh dấu đọc hết thông báo.');
    }

    public function settings(StockQueryService $stock): View
    {
        $this->requireRoles(['owner']);
        $types = NotificationTypes::configurable();

        return view('system.f03.settings', [
            'types' => $types,
            'recipients' => NotificationTypes::recipients(),
            'roles' => array_intersect_key(StaffRoles::LABELS, array_flip(array_merge(...array_column($types, 'roles')))),
            'days' => [
                'stock_expiry_days' => $stock->expiryDays(),
                'debt_due_warning_days' => ShopSettings::int('debt_due_warning_days'),
                'asset_maintenance_warning_days' => ShopSettings::int('asset_maintenance_warning_days'),
            ],
            'staff' => User::query()->where('active', true)->orderBy('name')->get(['id', 'name', 'role']),
            'sentMessages' => $this->inbox->sentMessages(),
        ]);
    }

    public function saveSettings(Request $request, StockQueryService $stock): RedirectResponse
    {
        $this->requireRoles(['owner']);
        $data = $request->validate([
            'recipients' => 'nullable|array',
            'recipients.*' => 'array',
            'recipients.*.*' => 'string|max:20',
            'stock_expiry_days' => 'required|integer|min:1|max:365',
            'debt_due_warning_days' => 'required|integer|min:1|max:90',
            'asset_maintenance_warning_days' => 'required|integer|min:1|max:90',
        ], attributes: [
            'stock_expiry_days' => 'số ngày báo trước nguyên liệu hết hạn',
            'debt_due_warning_days' => 'số ngày báo trước công nợ đến hạn',
            'asset_maintenance_warning_days' => 'số ngày báo trước lịch bảo trì',
        ]);

        NotificationTypes::save($data['recipients'] ?? []);
        if ((int) $data['stock_expiry_days'] !== $stock->expiryDays()) {
            $stock->setExpiryDays((int) $data['stock_expiry_days']);
        }
        $changes = ShopSettings::save([
            'debt_due_warning_days' => (string) $data['debt_due_warning_days'],
            'asset_maintenance_warning_days' => (string) $data['asset_maintenance_warning_days'],
        ]);
        if ($changes !== []) {
            $this->auditAction('settings.updated', 'settings', 0, $changes);
        }
        $this->scanner->scanUpkeep();

        return redirect()->route('f03.settings')->with('success', 'Đã lưu cài đặt thông báo.');
    }

    private function isOwner(): bool
    {
        return RbacService::hasAnyRole(['owner']);
    }
}
