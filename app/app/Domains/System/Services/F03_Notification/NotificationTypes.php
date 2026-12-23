<?php

namespace App\Domains\System\Services\F03_Notification;

use App\Domains\Shared\AuditService;
use App\Support\ShopSettings;

/**
 * The kinds of notification the web sends and which roles hear about each of them (SRS F03.17).
 *
 * "roles" are the jobs a kind can be sent to: their people can open the page it leads to. "default" are the ones that
 * get it until the owner chooses otherwise. A kind without roles is sent by the part of the web it is about, and always.
 */
final class NotificationTypes
{
    private const SETTING = 'notification_roles';

    /**
     * @var array<string, array{label: string, icon: string, roles: list<string>, default: list<string>}>
     */
    public const ALL = [
        'order.new' => [
            'label' => 'Đơn mới chờ xác nhận', 'icon' => 'bi-receipt',
            'roles' => ['owner', 'cashier'], 'default' => ['owner', 'cashier'],
        ],
        'guest.call' => [
            'label' => 'Khách gọi nhân viên', 'icon' => 'bi-hand-index-thumb',
            'roles' => ['owner', 'manager', 'cashier', 'waiter'], 'default' => ['owner', 'manager', 'cashier', 'waiter'],
        ],
        'guest.bill' => [
            'label' => 'Khách muốn thanh toán', 'icon' => 'bi-cash-coin',
            'roles' => ['owner', 'manager', 'cashier', 'waiter'], 'default' => ['owner', 'manager', 'cashier'],
        ],
        'kitchen.ready' => [
            'label' => 'Món đã pha xong, chờ mang ra', 'icon' => 'bi-cup-hot',
            'roles' => ['owner', 'manager', 'cashier', 'waiter'], 'default' => ['cashier', 'waiter'],
        ],
        'kitchen.problem' => [
            'label' => 'Pha chế báo hết hoặc không làm được món', 'icon' => 'bi-exclamation-octagon',
            'roles' => ['owner', 'manager', 'warehouse'], 'default' => ['owner', 'manager', 'warehouse'],
        ],
        'item.cancelled' => [
            'label' => 'Món bị hủy', 'icon' => 'bi-x-circle',
            'roles' => ['owner', 'manager', 'cashier', 'waiter', 'barista'], 'default' => ['manager', 'waiter', 'barista'],
        ],
        'payment.received' => [
            'label' => 'Khách đã thanh toán', 'icon' => 'bi-check2-circle',
            'roles' => ['owner', 'manager', 'cashier', 'waiter'], 'default' => ['waiter'],
        ],
        'booking.new' => [
            'label' => 'Đặt bàn mới', 'icon' => 'bi-calendar-check',
            'roles' => ['owner', 'manager', 'cashier', 'waiter'], 'default' => ['owner', 'manager', 'cashier'],
        ],
        'money.unusual' => [
            'label' => 'Hoàn tiền, chuyển khoản không khớp', 'icon' => 'bi-shield-exclamation',
            'roles' => ['owner', 'manager', 'accountant'], 'default' => ['owner', 'manager'],
        ],
        'shift.attention' => [
            'label' => 'Ca lệch két hoặc chưa chốt', 'icon' => 'bi-safe',
            'roles' => ['owner', 'manager'], 'default' => ['owner', 'manager'],
        ],
        'approval.needed' => [
            'label' => 'Việc chờ duyệt', 'icon' => 'bi-check2-square',
            'roles' => ['owner', 'manager', 'accountant'], 'default' => ['owner', 'manager', 'accountant'],
        ],
        'stock.low' => [
            'label' => 'Nguyên liệu sắp hết', 'icon' => 'bi-box-seam',
            'roles' => ['owner', 'manager', 'warehouse'], 'default' => ['owner', 'manager', 'warehouse'],
        ],
        'stock.expiry' => [
            'label' => 'Nguyên liệu hết hạn', 'icon' => 'bi-calendar-x',
            'roles' => ['owner', 'manager', 'warehouse'], 'default' => ['owner', 'manager', 'warehouse'],
        ],
        'debt.due' => [
            'label' => 'Công nợ đến hạn', 'icon' => 'bi-credit-card-2-front',
            'roles' => ['owner', 'accountant'], 'default' => ['owner', 'accountant'],
        ],
        'asset.maintenance' => [
            'label' => 'Thiết bị đến lịch bảo trì', 'icon' => 'bi-tools',
            'roles' => ['owner', 'accountant'], 'default' => ['owner', 'accountant'],
        ],
        'customer.message' => [
            'label' => 'Đánh giá và lời nhắn của khách', 'icon' => 'bi-chat-dots',
            'roles' => ['owner'], 'default' => ['owner'],
        ],
        'schedule.mine' => ['label' => 'Lịch làm và đơn của bạn', 'icon' => 'bi-calendar-week', 'roles' => [], 'default' => []],
        'finance.alert' => ['label' => 'Cảnh báo sổ quỹ', 'icon' => 'bi-piggy-bank', 'roles' => [], 'default' => []],
        'system.error' => ['label' => 'Lỗi hệ thống', 'icon' => 'bi-cpu', 'roles' => [], 'default' => []],
    ];

    /**
     * What a message written by a person, not by the web, is shown as.
     */
    private const MESSAGE = ['label' => 'Tin nhắn trong quán', 'icon' => 'bi-megaphone'];

    /**
     * Kinds the owner can send to other roles.
     *
     * @return array<string, array{label: string, icon: string, roles: list<string>, default: list<string>}>
     */
    public static function configurable(): array
    {
        return array_filter(self::ALL, fn (array $type): bool => $type['roles'] !== []);
    }

    public static function label(?string $event): string
    {
        return self::ALL[$event]['label'] ?? self::MESSAGE['label'];
    }

    public static function icon(?string $event): string
    {
        return self::ALL[$event]['icon'] ?? self::MESSAGE['icon'];
    }

    /**
     * The roles that hear about each kind right now.
     *
     * @return array<string, list<string>>
     */
    public static function recipients(): array
    {
        $chosen = json_decode(ShopSettings::get(self::SETTING), true);
        $roles = [];
        foreach (self::configurable() as $event => $type) {
            $roles[$event] = array_values(array_intersect($type['roles'], $chosen[$event] ?? $type['default']));
        }

        return $roles;
    }

    /**
     * Keep the owner's choice of roles for every kind; a role a kind cannot be sent to is left out.
     *
     * @param  array<string, list<string>>  $chosen
     */
    public static function save(array $chosen): void
    {
        $before = self::recipients();
        $roles = [];
        foreach (self::configurable() as $event => $type) {
            $roles[$event] = array_values(array_intersect($type['roles'], $chosen[$event] ?? []));
        }
        ShopSettings::save([self::SETTING => json_encode($roles)]);
        $changed = array_filter($roles, fn (array $now, string $event): bool => $now !== $before[$event], ARRAY_FILTER_USE_BOTH);
        if ($changed !== []) {
            AuditService::record('notification.recipients_changed', 'setting', 0, [], array_intersect_key($before, $changed), $changed);
        }
    }
}
