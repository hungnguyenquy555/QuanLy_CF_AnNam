<?php

// Phân hệ E & F — CRM, Marketing, CMS & Hệ thống (E01..E04, F01, F03).
// Route đã được ghép trực tiếp từ docs/routes-proposals/ (2026-12-24). Sửa route của phân hệ này tại đây; file đề xuất chỉ còn là lưu trữ.
// F01 có cả route công khai, nên mỗi nhóm tự khai báo middleware (web, auth:web, EnsureOwnerTwoFactor).

use App\Domains\Crm\Controllers\E01_CrmController;
use App\Domains\Crm\Controllers\E02_LoyaltyController;
use App\Domains\Crm\Controllers\E03_PromotionController;
use App\Domains\Crm\Controllers\E04_VoucherController;
use App\Domains\System\Controllers\F01_AuthController;
use App\Domains\System\Controllers\F03_NotificationController;
use App\Domains\System\Controllers\F10_AiController;
use App\Http\Middleware\EnsureOwnerTwoFactor;
use Illuminate\Support\Facades\Route;

// ---- E01 (ghép từ docs/routes-proposals/E01.php) ----
// Quản lý khách hàng / CRM (E01.01..E01.23).
Route::middleware(['web', 'auth:web', EnsureOwnerTwoFactor::class])->prefix('crm/e01')->name('e01.')->group(function (): void {
    // Danh sách, tìm kiếm, lọc, phân loại (E01.12..E01.15, E01.19) và tra cứu tại quầy (E01.04, E01.05)
    Route::get('/', [E01_CrmController::class, 'index'])->name('index');
    Route::get('/lookup', [E01_CrmController::class, 'lookup'])->name('lookup');

    // Hồ sơ khách: tạo, xem, sửa, nhãn, ghi chú, đồng ý quảng cáo, cấp mã (E01.01..E01.11, E01.16, E01.18, E01.21)
    Route::post('/customers', [E01_CrmController::class, 'store'])->name('customers.store');
    Route::post('/customers/assign-codes', [E01_CrmController::class, 'assignCodes'])->name('customers.assign-codes');
    Route::get('/customers/{id}', [E01_CrmController::class, 'show'])->whereNumber('id')->name('customers.show');
    Route::put('/customers/{id}', [E01_CrmController::class, 'update'])->whereNumber('id')->name('customers.update');
    Route::post('/customers/{id}/tags', [E01_CrmController::class, 'tags'])->whereNumber('id')->name('customers.tags');
    Route::post('/customers/{id}/notes', [E01_CrmController::class, 'addNote'])->whereNumber('id')->name('customers.notes');
    Route::post('/customers/{id}/consent', [E01_CrmController::class, 'consent'])->whereNumber('id')->name('customers.consent');
    Route::post('/customers/{id}/unlock-login', [E01_CrmController::class, 'unlockLogin'])->whereNumber('id')->name('customers.unlock-login');

    // Nhóm khách hàng tĩnh / VIP / điều kiện động (E01.14, E01.17)
    Route::get('/groups', [E01_CrmController::class, 'groups'])->name('groups.index');
    Route::post('/groups', [E01_CrmController::class, 'storeGroup'])->name('groups.store');
    Route::post('/groups/{groupId}/members', [E01_CrmController::class, 'addGroupMembers'])->whereNumber('groupId')->name('groups.members.add');
    Route::delete('/groups/{groupId}/members/{customerId}', [E01_CrmController::class, 'removeGroupMember'])
        ->whereNumber('groupId')->whereNumber('customerId')->name('groups.members.remove');

    // Phát hiện và hợp nhất hồ sơ trùng (E01.20)
    Route::get('/duplicates', [E01_CrmController::class, 'duplicates'])->name('duplicates');
    Route::get('/merge/preview', [E01_CrmController::class, 'mergePreview'])->name('merge.preview');
    Route::post('/merge', [E01_CrmController::class, 'merge'])->name('merge');

    // Nhập / xuất danh sách khách (E01.22, E01.23)
    Route::get('/import', [E01_CrmController::class, 'importForm'])->name('import.form');
    Route::post('/import/preview', [E01_CrmController::class, 'importPreview'])->name('import.preview');
    Route::post('/import', [E01_CrmController::class, 'importCommit'])->name('import.commit');
    Route::get('/export', [E01_CrmController::class, 'export'])->name('export');
});

// ---- E02 (ghép từ docs/routes-proposals/E02.php) ----
// Quản lý thành viên và tích điểm (E02.01..E02.20).
Route::middleware(['web', 'auth:web', EnsureOwnerTwoFactor::class])->prefix('crm/e02')->name('e02.')->group(function (): void {
    // Tổng quan: quy tắc, hạng, thống kê, danh sách thành viên (E02.02–E02.06, E02.20)
    Route::get('/', [E02_LoyaltyController::class, 'index'])->name('index');
    Route::get('/stats', [E02_LoyaltyController::class, 'stats'])->name('stats');

    // Hạng thành viên, điều kiện lên/duy trì hạng, quyền lợi (E02.02–E02.05)
    Route::post('/tiers', [E02_LoyaltyController::class, 'storeTier'])->name('tiers.store');
    Route::post('/tiers/review', [E02_LoyaltyController::class, 'reviewTiers'])->name('tiers.review');
    Route::put('/tiers/{id}', [E02_LoyaltyController::class, 'updateTier'])->whereNumber('id')->name('tiers.update');
    Route::post('/tiers/{id}/toggle', [E02_LoyaltyController::class, 'toggleTier'])->whereNumber('id')->name('tiers.toggle');

    // Thẻ, QR, lịch sử, điều chỉnh, đổi điểm lấy voucher (E02.08, E02.13, E02.15–E02.17)
    Route::get('/members/{customerId}', [E02_LoyaltyController::class, 'member'])->whereNumber('customerId')->name('members.show');
    Route::get('/members/{customerId}/qr', [E02_LoyaltyController::class, 'qr'])->whereNumber('customerId')->name('members.qr');
    Route::post('/members/{customerId}/adjust', [E02_LoyaltyController::class, 'adjust'])->whereNumber('customerId')->middleware('throttle:30,1')->name('members.adjust');
    Route::post('/members/{customerId}/redeem-voucher', [E02_LoyaltyController::class, 'redeemVoucher'])->whereNumber('customerId')->middleware('throttle:30,1')->name('members.redeem-voucher');
    Route::post('/qr/resolve', [E02_LoyaltyController::class, 'resolveQr'])->middleware('throttle:60,1')->name('qr.resolve');

    // Dùng điểm giảm giá trên đơn / hoàn điểm giữ (E02.10)
    Route::post('/orders/{orderId}/points', [E02_LoyaltyController::class, 'applyOrderPoints'])->whereNumber('orderId')->name('orders.points.apply');
    Route::post('/orders/{orderId}/points/release', [E02_LoyaltyController::class, 'releaseOrderPoints'])->whereNumber('orderId')->name('orders.points.release');

    // Thẻ thành viên trả phí: bán tại quầy, áp / gỡ giảm giá mỗi ngày trên đơn đang mở
    Route::get('/paid-cards', [E02_LoyaltyController::class, 'paidCards'])->name('paid-cards');
    Route::post('/paid-cards', [E02_LoyaltyController::class, 'sellPaidCard'])->middleware('throttle:30,1')->name('paid-cards.sell');
    Route::post('/orders/{orderId}/paid-card', [E02_LoyaltyController::class, 'applyPaidCard'])->whereNumber('orderId')->middleware('throttle:60,1')->name('orders.paid-card.apply');
    Route::post('/orders/{orderId}/paid-card/release', [E02_LoyaltyController::class, 'releasePaidCard'])->whereNumber('orderId')->name('orders.paid-card.release');

    // Hết hạn, thu hồi đơn hủy, thưởng sinh nhật / sự kiện (E02.12, E02.14, E02.18, E02.19)
    Route::post('/expire', [E02_LoyaltyController::class, 'expire'])->name('expire');
    Route::post('/reconcile-cancellations', [E02_LoyaltyController::class, 'reconcileCancellations'])->name('reconcile-cancellations');
    Route::post('/bonus/birthday', [E02_LoyaltyController::class, 'birthdayBonus'])->name('bonus.birthday');
    Route::post('/bonus/event', [E02_LoyaltyController::class, 'eventBonus'])->name('bonus.event');
});

// ---- E03 (ghép từ docs/routes-proposals/E03.php) ----
// Quản lý khuyến mãi (E03.01..E03.25).
Route::middleware(['web', 'auth:web', EnsureOwnerTwoFactor::class])->prefix('crm/e03')->name('e03.')->group(function (): void {
    // Route tĩnh đặt trước các route {id}
    Route::get('/', [E03_PromotionController::class, 'index'])->name('index');
    Route::get('/create', [E03_PromotionController::class, 'create'])->name('create');
    Route::post('/', [E03_PromotionController::class, 'store'])->name('store');
    Route::get('/stats', [E03_PromotionController::class, 'stats'])->name('stats');
    Route::post('/evaluate', [E03_PromotionController::class, 'evaluate'])->name('evaluate');
    Route::post('/orders/{orderId}/apply', [E03_PromotionController::class, 'applyToOrder'])
        ->whereNumber('orderId')
        ->name('orders.apply');

    // Route chi tiết / vòng đời theo {id}
    Route::get('/{id}/edit', [E03_PromotionController::class, 'edit'])->whereNumber('id')->name('edit');
    Route::put('/{id}', [E03_PromotionController::class, 'update'])->whereNumber('id')->name('update');
    Route::post('/{id}/activate', [E03_PromotionController::class, 'activate'])->whereNumber('id')->name('activate');
    Route::post('/{id}/pause', [E03_PromotionController::class, 'pause'])->whereNumber('id')->name('pause');
    Route::delete('/{id}', [E03_PromotionController::class, 'destroy'])->whereNumber('id')->name('destroy');
});

// ---- E04 (ghép từ docs/routes-proposals/E04.php) ----
// Quản lý voucher (E04.01..E04.17).
Route::middleware(['web', 'auth:web', EnsureOwnerTwoFactor::class])->prefix('crm/e04')->name('e04.')->group(function (): void {
    // Danh sách, tạo mới, thống kê và danh sách chưa dùng/sắp hết hạn (route tĩnh đặt trước {id})
    Route::get('/', [E04_VoucherController::class, 'index'])->name('index');
    Route::get('/create', [E04_VoucherController::class, 'create'])->name('create');
    Route::get('/stats', [E04_VoucherController::class, 'stats'])->name('stats');
    Route::get('/unused', [E04_VoucherController::class, 'unused'])->name('unused');

    // Tạo đơn lẻ, tạo hàng loạt và phát hành tự động (E04.01, E04.02, E04.11)
    Route::post('/', [E04_VoucherController::class, 'store'])->name('store');
    Route::post('/batch', [E04_VoucherController::class, 'batchStore'])->name('batch.store');
    Route::post('/auto-issue', [E04_VoucherController::class, 'autoIssue'])->name('auto-issue');

    // Kiểm tra hợp lệ và vòng đời giữ chỗ -> chốt dùng -> giải phóng -> xử lý hủy/hoàn đơn (E04.12, E04.14)
    Route::post('/validate', [E04_VoucherController::class, 'validateCode'])->name('validate');
    Route::post('/orders/{orderId}/hold', [E04_VoucherController::class, 'hold'])->whereNumber('orderId')->name('orders.hold');
    Route::post('/orders/{orderId}/commit', [E04_VoucherController::class, 'commit'])->whereNumber('orderId')->name('orders.commit');
    Route::post('/orders/{orderId}/release', [E04_VoucherController::class, 'release'])->whereNumber('orderId')->name('orders.release');
    Route::post('/orders/{orderId}/cancel-handle', [E04_VoucherController::class, 'cancelHandle'])->whereNumber('orderId')->name('orders.cancel-handle');

    // Chi tiết, cập nhật và thu hồi voucher (E04.13, E04.15)
    Route::get('/{id}', [E04_VoucherController::class, 'show'])->whereNumber('id')->name('show');
    Route::put('/{id}', [E04_VoucherController::class, 'update'])->whereNumber('id')->name('update');
    Route::post('/{id}/revoke', [E04_VoucherController::class, 'revoke'])->whereNumber('id')->name('revoke');
});

// ---- F01 (ghép từ docs/routes-proposals/F01.php) ----
// Xác thực và quản lý tài khoản.
// Đăng nhập, thử thách 2FA, cài 2FA, đổi mật khẩu, đăng xuất: dùng route chuẩn trong web.php
// (/login, /login/two-factor, /account/two-factor, /account/password, /logout). Không mở lại ở đây.

Route::middleware(['web'])->prefix('sys/f01')->name('f01.')->group(function (): void {
    // Công khai: quên mật khẩu nhân viên (F01.04), có throttle và không lộ email tồn tại hay không.
    Route::get('/forgot-password', [F01_AuthController::class, 'forgotPasswordForm'])->name('password.forgot');
    Route::post('/forgot-password', [F01_AuthController::class, 'sendPasswordResetLink'])->middleware('throttle:10,1')->name('password.forgot.send');
    Route::get('/reset-password/{token}', [F01_AuthController::class, 'resetPasswordForm'])->where('token', '[A-Za-z0-9]{64}')->name('password.reset');
    Route::post('/reset-password', [F01_AuthController::class, 'resetPassword'])->middleware('throttle:10,1')->name('password.reset.submit');
});

Route::middleware(['web', 'auth:web', EnsureOwnerTwoFactor::class])->prefix('sys/f01')->name('f01.')->group(function (): void {
    Route::get('/', [F01_AuthController::class, 'profile'])->name('index');
    Route::get('/profile', [F01_AuthController::class, 'profile'])->name('profile');
    Route::post('/profile', [F01_AuthController::class, 'updateProfile'])->middleware('throttle:10,1')->name('profile.update');
    Route::get('/profile/avatar', [F01_AuthController::class, 'showAvatar'])->name('profile.avatar');

    Route::get('/sessions', [F01_AuthController::class, 'sessions'])->name('sessions');
    Route::post('/sessions/revoke-others', [F01_AuthController::class, 'revokeOtherSessions'])->name('sessions.revoke-others');
    Route::post('/sessions/{sessionId}/revoke', [F01_AuthController::class, 'revokeSession'])->where('sessionId', '[A-Za-z0-9]+')->name('sessions.revoke');

    Route::get('/login-history', [F01_AuthController::class, 'loginHistory'])->name('login-history');

    Route::get('/security', [F01_AuthController::class, 'securityIndex'])->name('security');
    Route::post('/security/users/{id}/lock', [F01_AuthController::class, 'lockUser'])->whereNumber('id')->name('security.lock');
    Route::post('/security/users/{id}/unlock', [F01_AuthController::class, 'unlockUser'])->whereNumber('id')->name('security.unlock');
    Route::post('/security/users/{id}/revoke-sessions', [F01_AuthController::class, 'revokeUserSessions'])->whereNumber('id')->name('security.revoke-sessions');
});

// ---- F03 (ghép từ docs/routes-proposals/F03.php) ----
// Quản lý thông báo. Mọi nhân viên có chuông và trang thông báo của riêng mình;
// phần cài đặt chỉ dành cho chủ quán (kiểm tra trong controller).

Route::middleware(['web', 'auth:web', EnsureOwnerTwoFactor::class])->prefix('sys/f03')->name('f03.')->group(function (): void {
    Route::get('/', [F03_NotificationController::class, 'index'])->name('index');
    Route::get('/feed', [F03_NotificationController::class, 'feed'])->name('feed');
    Route::post('/read-all', [F03_NotificationController::class, 'readAll'])->name('read-all');
    Route::post('/{id}/open', [F03_NotificationController::class, 'open'])->whereNumber('id')->name('open');
    Route::get('/settings', [F03_NotificationController::class, 'settings'])->name('settings');
    Route::post('/settings', [F03_NotificationController::class, 'saveSettings'])->name('settings.save');
});

// ---- F10 (PR 3: Trợ lý cuối ngày + Gemini API tùy chọn) ----
Route::middleware(['web', 'auth:web', EnsureOwnerTwoFactor::class])->prefix('sys/f10')->name('f10.')->group(function (): void {
    Route::get('/', [F10_AiController::class, 'index'])->name('index');
    Route::post('/brief', [F10_AiController::class, 'generate'])->middleware('throttle:10,1')->name('brief');
});
