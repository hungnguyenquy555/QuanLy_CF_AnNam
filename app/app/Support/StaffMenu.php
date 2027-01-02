<?php

namespace App\Support;

use App\Domains\Shared\RbacService;
use App\Models\User;

/**
 * The staff menu: which screens each person works on, grouped by area of the shop.
 *
 * A screen is offered only to people it opens for, so the menu never leads to a "no permission" page. The conditions
 * repeat the checks in the screens' own controllers; StaffMenuTest opens every offered screen as every role.
 *
 * Several jobs have an older and a newer screen. On 2026-12-23 the owner chose the one the menu leads to (for the
 * overview on 2027-01-02); the other one is offered only to people the chosen one does not open for. Its address still
 * works and marks the chosen screen as the current one. The pairs are listed in docs/reports/giai-doan-1.md.
 */
final class StaffMenu
{
    /**
     * The whole menu stays unfolded up to this many screens; longer ones open only the group in use.
     */
    private const UNFOLDED_LIMIT = 20;

    /**
     * The screen each role starts on after signing in.
     */
    private const HOME = [
        'owner' => 'staff.dashboard',
        'manager' => 'd12.index',
        'cashier' => 'staff.dashboard',
        'waiter' => 'b02.index',
        'barista' => 'c01.index',
        'warehouse' => 'c04.index',
        'accountant' => 'd12.index',
        'marketing' => 'e03.index',
    ];

    /**
     * Addresses that are a page of their own, not the start of other screens' addresses.
     */
    private const EXACT_ONLY = ['staff', 'admin'];

    /** @var list<string> */
    private readonly array $roles;

    /** @var list<string> */
    private readonly array $permissions;

    private function __construct(private readonly User $user)
    {
        $this->roles = RbacService::rolesOf($user);
        $this->permissions = RbacService::permissionsOf($user);
    }

    /**
     * The menu of one person, with the screen at the given address marked as the current one.
     *
     * @return list<array{label: string, icon: string, open: bool, links: list<array{route: string, label: string, icon: string, active: bool, isNew: bool}>}>
     */
    public static function for(User $user, string $currentPath = ''): array
    {
        $groups = [];
        foreach ((new self($user))->groups() as [$label, $icon, $links]) {
            $links = array_values(array_filter($links));
            if ($links !== []) {
                $groups[] = ['label' => $label, 'icon' => $icon, 'links' => $links];
            }
        }

        $current = self::currentRoute($groups, $currentPath);
        $screenCount = array_sum(array_map(fn (array $group): int => count($group['links']), $groups));

        return array_map(function (array $group) use ($current, $screenCount): array {
            $links = array_map(fn (array $link): array => [
                'route' => $link['route'], 'label' => $link['label'], 'icon' => $link['icon'],
                'active' => $link['route'] === $current, 'isNew' => $link['isNew'],
            ], $group['links']);

            return [
                'label' => $group['label'], 'icon' => $group['icon'], 'links' => $links,
                'open' => $screenCount <= self::UNFOLDED_LIMIT || in_array(true, array_column($links, 'active'), true),
            ];
        }, $groups);
    }

    /**
     * Address of the screen a person starts on: the main one of their role, or the first one they are offered.
     */
    public static function home(User $user): string
    {
        $offered = self::offeredRoutes($user);
        $main = self::HOME[$user->role] ?? null;

        return route(in_array($main, $offered, true) ? $main : $offered[0]);
    }

    /**
     * Whether the menu offers a screen to this person, for links to it from other pages.
     */
    public static function offers(User $user, string $route): bool
    {
        return in_array($route, self::offeredRoutes($user), true);
    }

    /**
     * The route that opens an order for this person: the full order page, the newer payment page, or none.
     */
    public static function orderRoute(User $user): ?string
    {
        return match (true) {
            StaffRoles::can($user->role, 'orders') => 'staff.orders.show',
            RbacService::allowed('orders.view', $user) => 'b04.show',
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    private static function offeredRoutes(User $user): array
    {
        return array_column(array_merge(...array_column(self::for($user), 'links')), 'route');
    }

    /**
     * The offered screen the given address belongs to: the one whose own address matches the longest part of it.
     *
     * @param  list<array{links: list<array{route: string, paths: list<string>}>}>  $groups
     */
    private static function currentRoute(array $groups, string $currentPath): ?string
    {
        $current = null;
        $longest = 0;
        foreach (array_merge(...array_column($groups, 'links')) as $link) {
            foreach ($link['paths'] as $path) {
                $isInside = $currentPath === $path
                    || (! in_array($path, self::EXACT_ONLY, true) && str_starts_with($currentPath, $path.'/'));
                if ($isInside && strlen($path) > $longest) {
                    $current = $link['route'];
                    $longest = strlen($path);
                }
            }
        }

        return $current;
    }

    /**
     * @return list<array{string, string, list<array{route: string, label: string, icon: string, paths: list<string>, isNew: bool}|null>}>
     */
    private function groups(): array
    {
        $isOwner = $this->isOwner();
        $counter = $this->hasRole('manager', 'cashier', 'waiter');
        $editsCatalog = $this->can('catalog.edit');
        $seesStock = $this->hasRole('manager', 'warehouse', 'accountant') && $this->can('inventory.view', 'inventory.cost_view');
        $seesCustomers = $this->can('crm.view');
        $seesReports = $this->hasRole('manager', 'accountant') && $this->can('reports.view');

        return [
            ['Bán hàng', 'bi-shop', [
                $this->link($this->screen('dashboard'), 'staff.dashboard', 'Vận hành', 'bi-cup-hot'),
                $this->link($this->screen('floor'), 'staff.floor', 'Sơ đồ bàn', 'bi-grid-3x3-gap', ['staff/tables', 'pos/b02', 'pos/b01']),
                $this->link($counter && ! $this->screen('floor'), 'b02.index', 'Sơ đồ bàn', 'bi-grid-3x3-gap'),
                $this->link($counter && ! $this->screen('orders'), 'b01.index', 'Bán tại quầy', 'bi-display'),
                $this->link($this->can('kitchen.operate', 'kitchen.serve'), 'c01.index', 'Màn pha chế', 'bi-fire', ['staff/kitchen']),
                $this->link($this->screen('orders'), 'staff.orders', 'Đơn hàng', 'bi-receipt', ['staff/takeaway', 'pos/b04/orders']),
                $this->newLink($this->hasRole('manager', 'cashier', 'accountant'), 'b05.index', 'Hóa đơn', 'bi-receipt-cutoff'),
                $this->newLink($counter, 'c07.index', 'Đặt bàn', 'bi-calendar-check', ['staff/reservations']),
                $this->newLink($counter, 'c08.index', 'Giao hàng', 'bi-truck', ['staff/deliveries']),
                $this->link($this->screen('deliveries') && ! $counter, 'staff.deliveries', 'Giao hàng', 'bi-truck'),
                $this->newLink($this->can('shifts.own', 'shifts.approve', 'shifts.view'), 'b06.index', 'Ca & két tiền', 'bi-safe', ['staff/shift']),
                $this->link($this->hasRole('manager', 'cashier'), 'e02.paid-cards', 'Thẻ thành viên', 'bi-person-badge'),
            ]],
            ['Báo cáo', 'bi-bar-chart-line', [
                $this->link($isOwner, 'admin.dashboard', 'Tổng quan', 'bi-speedometer2', ['mgmt/d12']),
                $this->link(! $isOwner && $seesReports, 'd12.index', 'Tổng quan', 'bi-speedometer2'),
                $this->newLink($seesReports, 'd13.index', 'Báo cáo', 'bi-bar-chart-line', ['admin/reports']),
                $this->newLink($seesReports, 'f10.index', 'Trợ lý cuối ngày', 'bi-stars'),
            ]],
            ['Thực đơn', 'bi-journal-text', [
                $this->link($isOwner, 'admin.products', 'Thực đơn', 'bi-journal-text', ['mgmt/d02']),
                $this->link(! $isOwner && $this->can('catalog.edit', 'inventory.cost_view'), 'd02.index', 'Sản phẩm & giá vốn', 'bi-cup-straw'),
                $this->newLink($editsCatalog, 'd01.index', 'Danh mục món', 'bi-tags'),
                $this->newLink($this->hasRole('manager') && $this->can('catalog.view'), 'd03.index', 'Size, topping & tùy chọn', 'bi-sliders', ['admin/options']),
                $this->newLink($this->can('catalog.edit', 'inventory.cost_view'), 'd04.index', 'Combo', 'bi-collection'),
                $this->newLink($this->seesRecipes(), 'c03.index', 'Công thức pha chế', 'bi-clipboard-check'),
            ]],
            ['Kho & mua hàng', 'bi-box-seam', [
                $this->newLink($seesStock, 'c02.index', 'Nguyên liệu', 'bi-basket', ['admin/inventory']),
                $this->newLink($seesStock, 'c04.index', 'Kho & kiểm kê', 'bi-boxes', ['admin/warehouse']),
                $this->newLink($this->seesSuppliers(), 'c05.index', 'Nhà cung cấp', 'bi-building', ['admin/suppliers']),
                $this->newLink($this->seesPurchasing(), 'c06.index', 'Mua & nhập hàng', 'bi-bag-check', ['admin/purchasing']),
            ]],
            ['Khách hàng', 'bi-person-hearts', [
                $this->link($isOwner, 'admin.crm', 'CRM & Marketing', 'bi-person-hearts'),
                $this->newLink($seesCustomers, 'e01.index', 'Khách hàng', 'bi-person-lines-fill'),
                $this->newLink(! $seesCustomers && $this->can('crm.lookup'), 'e01.index', 'Tra cứu khách', 'bi-search'),
                $this->newLink($seesCustomers, 'e02.index', 'Thành viên & điểm', 'bi-award'),
                $this->newLink($this->hasRole('manager', 'marketing', 'accountant') && $this->can('promotions.manage', 'crm.view'), 'e03.index', 'Khuyến mãi', 'bi-megaphone'),
                $this->newLink($this->can('vouchers.manage', 'crm.view'), 'e04.index', 'Voucher', 'bi-ticket-perforated'),
                $this->link($isOwner, 'admin.website', 'Website', 'bi-globe2'),
            ]],
            ['Nhân sự', 'bi-people', [
                $this->link($isOwner, 'admin.users', 'Nhân viên', 'bi-people'),
                $this->newLink($this->hasRole('manager') || $this->can('users.manage'), 'd05.index', 'Hồ sơ nhân viên', 'bi-file-earmark-person'),
                $this->newLink(true, 'd06.index', $this->hasRole('manager') ? 'Lịch & chấm công' : 'Lịch làm của tôi', 'bi-calendar-week'),
                $this->link($this->hasRole('manager', 'cashier'), 'd06.qr-board', 'Mã QR chấm công', 'bi-qr-code-scan'),
                $this->link(true, 'd06.me', 'Chấm công của tôi', 'bi-person-check', ['mgmt/d06/scan']),
                $this->newLink($this->can('payroll.manage'), 'd07.index', 'Bảng lương', 'bi-cash-coin'),
                $this->newLink(! $isOwner, 'd07.my-payslips', 'Phiếu lương của tôi', 'bi-wallet2'),
            ]],
            ['Tài chính', 'bi-cash-stack', [
                $this->newLink($this->hasRole('manager') || $this->can('finance.manage'), 'd08.index', 'Thu chi', 'bi-arrow-left-right', ['admin/business']),
                $this->newLink($this->can('finance.manage'), 'd09.index', 'Sổ quỹ', 'bi-journal-bookmark'),
                $this->newLink($this->can('debts.manage'), 'd10.index', 'Công nợ', 'bi-credit-card-2-front'),
                $this->newLink($this->can('finance.manage', 'shifts.approve'), 'b04.reconcile', 'Đối soát chuyển khoản', 'bi-bank'),
                $this->newLink($this->can('assets.manage', 'finance.manage'), 'd11.index', 'Tài sản & thiết bị', 'bi-tools'),
            ]],
            ['Hệ thống', 'bi-gear', [
                $this->link($isOwner, 'admin.tables', 'Bàn & mã QR', 'bi-qr-code', ['pos/b02/manage']),
                $this->link(! $isOwner && $this->hasRole('manager'), 'b02.manage', 'Bàn & khu vực', 'bi-qr-code'),
                $this->link($isOwner, 'admin.settings', 'Cấu hình quán', 'bi-gear'),
                $this->link($isOwner, 'admin.audit-logs', 'Nhật ký thao tác', 'bi-clock-history'),
                $this->link($isOwner, 'admin.system', 'Hệ thống', 'bi-cpu'),
            ]],
        ];
    }

    /**
     * A screen of the menu, or null when it is not for this person.
     *
     * @param  list<string>  $alsoAt  other addresses that belong to the same screen
     * @return array{route: string, label: string, icon: string, paths: list<string>, isNew: bool}|null
     */
    private function link(bool $isOffered, string $route, string $label, string $icon, array $alsoAt = [], bool $isNew = false): ?array
    {
        return $isOffered ? [
            'route' => $route, 'label' => $label, 'icon' => $icon, 'isNew' => $isNew,
            'paths' => [ltrim(route($route, absolute: false), '/'), ...$alsoAt],
        ] : null;
    }

    /**
     * A screen added to the menu in December 2026, marked "Mới" for the owner.
     *
     * @param  list<string>  $alsoAt  other addresses that belong to the same screen
     * @return array{route: string, label: string, icon: string, paths: list<string>, isNew: bool}|null
     */
    private function newLink(bool $isOffered, string $route, string $label, string $icon, array $alsoAt = []): ?array
    {
        return $this->link($isOffered, $route, $label, $icon, $alsoAt, isNew: $this->isOwner());
    }

    /**
     * Same check as RecipeAccess::canViewAny().
     */
    private function seesRecipes(): bool
    {
        return $this->can('recipes.instructions', 'recipes.view', 'recipes.cost_view', 'recipes.manage', 'inventory.view', 'inventory.cost_view')
            || ($this->hasRole('manager') && $this->can('inventory.manage', 'catalog.edit'));
    }

    /**
     * Same check as SupplierAccess::canViewSuppliers().
     */
    private function seesSuppliers(): bool
    {
        return ($this->hasRole('manager', 'warehouse') && $this->can('suppliers.manage', 'inventory.manage'))
            || ($this->hasRole('accountant') && $this->can('debts.manage', 'finance.manage', 'inventory.cost_view'))
            || ($this->hasRole('manager', 'warehouse', 'accountant') && $this->can('suppliers.view'));
    }

    /**
     * Same check as PurchaseAccess::canView().
     */
    private function seesPurchasing(): bool
    {
        return $this->hasRole('manager', 'warehouse', 'accountant')
            && $this->can('purchasing.manage', 'inventory.manage', 'inventory.view', 'inventory.cost_view', 'debts.manage');
    }

    /**
     * Older screens check the account's main role only.
     */
    private function screen(string $screen): bool
    {
        return StaffRoles::can($this->user->role, $screen);
    }

    private function isOwner(): bool
    {
        return in_array('owner', $this->roles, true);
    }

    private function hasRole(string ...$roles): bool
    {
        return $this->isOwner() || array_intersect($roles, $this->roles) !== [];
    }

    private function can(string ...$anyOf): bool
    {
        return $this->isOwner() || array_intersect($anyOf, $this->permissions) !== [];
    }
}
