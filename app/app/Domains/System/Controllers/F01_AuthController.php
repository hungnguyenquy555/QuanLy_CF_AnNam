<?php

namespace App\Domains\System\Controllers;

use App\Domains\Shared\DomainController;
use App\Domains\Shared\RbacService;
use App\Domains\System\Services\F01_Auth\AccountSecurityService;
use App\Domains\System\Services\F01_Auth\PasswordSecurityService;
use App\Domains\System\Services\F01_Auth\SessionAndDeviceService;
use App\Models\User;
use App\Support\ShopMailbox;
use App\Support\ShopNetwork;
use App\Support\StaffEmailVerification;
use App\Support\TwoFactorEmail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * F01 — Xác thực và quản lý tài khoản nhân viên.
 *
 * Đăng nhập (/login), thử thách 2FA (/login/two-factor), cài 2FA (/account/two-factor),
 * đổi mật khẩu (/account/password) và đăng xuất (/logout) là luồng chuẩn trong web.php
 * (CafeController, TwoFactorController); module này KHÔNG mở lại các màn đó.
 * Ở đây chỉ có phần còn thiếu: quên mật khẩu nhân viên, hồ sơ, phiên/thiết bị,
 * đăng xuất từ xa, lịch sử đăng nhập và khóa/mở khóa tài khoản.
 */
class F01_AuthController extends DomainController
{
    private const MESSAGES = [
        'required' => 'Vui lòng nhập :attribute.',
        'string' => ':Attribute không hợp lệ.',
        'email' => 'Email chưa đúng định dạng.',
        'confirmed' => 'Xác nhận :attribute không khớp.',
        'min' => ':Attribute phải có ít nhất :min ký tự.',
        'max' => ':Attribute không được vượt quá :max ký tự.',
        'unique' => ':Attribute đã được sử dụng bởi tài khoản khác.',
        'regex' => ':Attribute chưa đúng định dạng.',
        'image' => 'Tệp tải lên phải là hình ảnh hợp lệ.',
        'mimes' => 'Chỉ hỗ trợ ảnh JPG, JPEG, PNG hoặc WEBP.',
    ];

    private const ATTRIBUTES = [
        'email' => 'email',
        'password' => 'mật khẩu',
        'current_password' => 'mật khẩu hiện tại',
        'name' => 'họ và tên',
        'phone' => 'số điện thoại',
        'avatar' => 'ảnh đại diện',
        'reason' => 'lý do',
        'token' => 'mã khôi phục',
    ];

    public function __construct(
        private readonly PasswordSecurityService $passwordSecurity,
        private readonly SessionAndDeviceService $sessions,
        private readonly AccountSecurityService $accountSecurity,
    ) {}

    /**
     * F01.04 — Form quên mật khẩu nhân viên.
     */
    public function forgotPasswordForm(): View
    {
        return view('system.f01.forgot-password', [
            'canSend' => ShopMailbox::configured(),
            'onlyOnShopWifi' => ShopNetwork::guestBase()['source'] === ShopNetwork::SOURCE_LAN_IP,
        ]);
    }

    /**
     * F01.04 — Gửi liên kết khôi phục (phản hồi giống nhau dù email có tồn tại hay không).
     */
    public function sendPasswordResetLink(Request $request): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:160'],
        ], self::MESSAGES, self::ATTRIBUTES);
        if (! ShopMailbox::configured()) {
            throw ValidationException::withMessages(['email' => 'Quán chưa có hộp thư gửi nên web không gửi được liên kết. Hãy nhờ chủ quán cấp mật khẩu mới.']);
        }

        $result = $this->passwordSecurity->requestReset($data['email'], (string) $request->ip());

        if ($result['rate_limited']) {
            $retry = (int) ($result['retry_after'] ?? 60);
            $message = "Bạn yêu cầu quá nhiều lần. Vui lòng thử lại sau {$retry} giây.";
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 429);
            }

            return back()->withErrors(['email' => $message]);
        }

        $message = 'Nếu email này là của một tài khoản nhân viên đang hoạt động, liên kết đặt mật khẩu mới đã được gửi. Hãy xem hộp thư, cả mục Thư rác.';
        if ($request->expectsJson()) {
            return response()->json(['message' => $message]);
        }

        return back()->with('success', $message);
    }

    /**
     * F01.04 — Form đặt lại mật khẩu bằng token một lần.
     */
    public function resetPasswordForm(string $token): View
    {
        return view('system.f01.reset-password', ['token' => $token]);
    }

    /**
     * F01.04 — Đặt lại mật khẩu; token bị hủy ngay khi dùng và mọi phiên cũ bị thu hồi.
     */
    public function resetPassword(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:128'],
            'email' => ['required', 'email', 'max:160'],
            'password' => ['required', 'confirmed', Password::min(12)->letters()->mixedCase()->numbers()],
        ], self::MESSAGES, self::ATTRIBUTES);

        if (! $this->passwordSecurity->resetPassword($data['email'], $data['token'], $data['password'])) {
            return back()->withErrors([
                'email' => 'Liên kết đặt lại mật khẩu không hợp lệ, đã được sử dụng hoặc đã hết hạn.',
            ])->onlyInput('email');
        }

        return redirect('/login')->with('success', 'Đã đặt lại mật khẩu thành công. Vui lòng đăng nhập lại.');
    }

    /**
     * F01.11 — Hồ sơ tài khoản đang đăng nhập.
     */
    public function profile(Request $request): View
    {
        $user = $this->authenticatedStaff();
        $branchId = $user->branch_id ? (int) $user->branch_id : $this->defaultBranchId();

        return view('system.f01.profile', [
            'user' => $user,
            'roles' => RbacService::rolesOf($user),
            'roleLabels' => RbacService::SYSTEM_ROLES,
            'branch' => DB::table('branches')->where('id', $branchId)->first(),
            'activeSessionCount' => $this->sessions->listUserSessions((int) $user->id, $request->session()->getId())
                ->where('is_expired', false)->count(),
            'canManageSecurity' => RbacService::hasAnyRole(['owner', 'manager'], $user),
        ]);
    }

    /**
     * F01.11 — Cập nhật tên, email, số điện thoại, ảnh; đổi email/điện thoại phải nhập lại mật khẩu.
     */
    public function updateProfile(Request $request): RedirectResponse|JsonResponse
    {
        $user = $this->authenticatedStaff();
        $this->lowercaseEmail($request);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:160', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9 .\-]{8,18}$/'],
            'avatar' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'current_password' => ['nullable', 'string', 'max:200'],
        ], self::MESSAGES, self::ATTRIBUTES);

        $changes = $this->accountSecurity->updateProfile(
            $user,
            $data,
            $request->file('avatar'),
            $data['current_password'] ?? null
        );
        $message = 'Đã cập nhật hồ sơ tài khoản.';
        if (isset($changes['email'])) {
            $message .= StaffEmailVerification::send($user)
                ? ' Đã gửi link xác thực đến '.TwoFactorEmail::masked($user->email).'. Hãy bấm link đó trước lần đăng nhập sau.'
                : ' Email mới chưa được xác thực vì quán chưa có hộp thư gửi mã.';
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'changed' => array_keys($changes)]);
        }

        return redirect()->route('f01.profile')->with('success', $message);
    }

    /**
     * F01.11 — Ảnh đại diện lưu riêng tư, chỉ chủ tài khoản xem được.
     */
    public function showAvatar(): StreamedResponse
    {
        $user = $this->authenticatedStaff();

        abort_unless(
            ! empty($user->avatar_path) && Storage::disk('local')->exists((string) $user->avatar_path),
            404,
            'Tài khoản chưa có ảnh đại diện.'
        );

        return Storage::disk('local')->response((string) $user->avatar_path, null, ['Cache-Control' => 'private, max-age=86400']);
    }

    /**
     * F01.06, F01.07 — Phiên và thiết bị đang đăng nhập của tài khoản hiện tại.
     */
    public function sessions(Request $request): View|JsonResponse
    {
        $user = $this->authenticatedStaff();
        $list = $this->sessions->listUserSessions((int) $user->id, $request->session()->getId());

        if ($request->expectsJson()) {
            return response()->json(['data' => $list->map(fn (object $row): array => [
                'id' => $row->id,
                'ip_address' => $row->ip_address,
                'device_label' => $row->device_label,
                'last_activity_at' => $row->last_activity_at->toIso8601String(),
                'expires_at' => $row->expires_at->toIso8601String(),
                'status' => $row->status_label,
                'is_current' => $row->is_current,
            ])->values()]);
        }

        return view('system.f01.sessions', [
            'user' => $user,
            'sessions' => $list,
            'canManageSecurity' => RbacService::hasAnyRole(['owner', 'manager'], $user),
        ]);
    }

    /**
     * F01.08 — Đăng xuất từ xa một phiên của chính mình (xóa ngay trên server).
     */
    public function revokeSession(Request $request, string $sessionId): RedirectResponse|JsonResponse
    {
        $user = $this->authenticatedStaff();
        $currentSessionId = $request->session()->getId();

        abort_unless($this->sessions->revokeOwnSession($user, $sessionId), 404, 'Không tìm thấy phiên đăng nhập thuộc tài khoản của bạn.');

        if (hash_equals($currentSessionId, $sessionId)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect('/login')->with('success', 'Đã thu hồi phiên hiện tại.');
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã đăng xuất thiết bị được chọn.']);
        }

        return redirect()->route('f01.sessions')->with('success', 'Đã đăng xuất thiết bị được chọn từ xa.');
    }

    /**
     * F01.03, F01.08 — Đăng xuất mọi thiết bị khác (dùng sau khi đổi mật khẩu).
     */
    public function revokeOtherSessions(Request $request): RedirectResponse|JsonResponse
    {
        $user = $this->authenticatedStaff();
        $count = $this->sessions->revokeOtherSessions($user, $request->session()->getId());

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã thu hồi phiên trên các thiết bị khác.', 'revoked' => $count]);
        }

        return redirect()->route('f01.sessions')->with('success', "Đã thu hồi {$count} phiên đăng nhập trên các thiết bị khác.");
    }

    /**
     * F01.10 — Lịch sử đăng nhập và sự kiện bảo mật (nhân viên chỉ thấy của mình).
     */
    public function loginHistory(Request $request): View
    {
        $user = $this->authenticatedStaff();
        $canViewAll = RbacService::hasAnyRole(['owner', 'manager'], $user) || RbacService::allowed('audit.view', $user);

        $filters = [
            'user_id' => $request->query('user_id'),
            'action' => $request->query('action'),
            'ip' => $request->query('ip'),
            'from' => $request->query('from'),
            'to' => $request->query('to'),
        ];

        return view('system.f01.login-history', [
            'user' => $user,
            'logs' => $this->accountSecurity->getLoginHistory($user, $filters, $canViewAll),
            'filters' => $filters,
            'canViewAll' => $canViewAll,
            'users' => $canViewAll ? $this->accountSecurity->listManagedUsers($user, []) : collect([$user]),
            'actionLabels' => AccountSecurityService::ACTION_LABELS,
            'canManageSecurity' => RbacService::hasAnyRole(['owner', 'manager'], $user),
        ]);
    }

    /**
     * F01.09 — Danh sách tài khoản để khóa / mở khóa / thu hồi phiên (Chủ quán, Quản lý).
     */
    public function securityIndex(Request $request): View
    {
        $this->requireRoles(['owner', 'manager']);
        $user = $this->authenticatedStaff();

        $filters = [
            'q' => $request->query('q'),
            'state' => $request->query('state'),
        ];

        return view('system.f01.security', [
            'user' => $user,
            'accounts' => $this->accountSecurity->listManagedUsers($user, $filters),
            'filters' => $filters,
            'roleLabels' => RbacService::SYSTEM_ROLES,
            'isOwner' => RbacService::hasAnyRole(['owner'], $user),
            'canManageSecurity' => true,
        ]);
    }

    /**
     * F01.09 — Khóa tài khoản bất thường (chờ review) và thu hồi ngay toàn bộ phiên.
     */
    public function lockUser(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $actor = $this->authenticatedStaff();

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ], self::MESSAGES, self::ATTRIBUTES);

        $revoked = $this->accountSecurity->lockUserAccount($id, $data['reason'], $actor);
        $message = 'Đã khóa tài khoản và đăng xuất khỏi mọi thiết bị.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'revoked' => $revoked]);
        }

        return redirect()->route('f01.security')->with('success', $message);
    }

    /**
     * F01.09 — Mở khóa tài khoản sau khi xác minh, đặt lại bộ đếm đăng nhập sai.
     */
    public function unlockUser(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $actor = $this->authenticatedStaff();

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ], self::MESSAGES, self::ATTRIBUTES);

        $this->accountSecurity->unlockUserAccount($id, $data['reason'], $actor);
        $message = 'Đã mở khóa tài khoản và đặt lại bộ đếm đăng nhập sai.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message]);
        }

        return redirect()->route('f01.security')->with('success', $message);
    }

    /**
     * F01.08, F01.09 — Quản trị viên thu hồi toàn bộ phiên của một tài khoản khác.
     */
    public function revokeUserSessions(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(['owner', 'manager']);
        $actor = $this->authenticatedStaff();

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ], self::MESSAGES, self::ATTRIBUTES);

        $target = DB::table('users')->where('id', $id)->whereNull('deleted_at')->first();
        abort_unless($target !== null, 404, 'Không tìm thấy tài khoản.');
        abort_if((int) $target->id === (int) $actor->id, 422, 'Hãy dùng trang Phiên đăng nhập để đăng xuất thiết bị của chính bạn.');
        $this->accountSecurity->guardManageableTarget($target, $actor);
        if ($target->branch_id !== null) {
            $this->requireBranch((int) $target->branch_id);
        }

        $reason = trim((string) ($data['reason'] ?? ''));
        $revoked = $this->sessions->revokeAllUserSessions(
            $id,
            (int) $actor->id,
            $reason !== '' ? $reason : 'Quản trị viên thu hồi phiên từ xa',
            $target->branch_id ? (int) $target->branch_id : null
        );
        $message = "Đã thu hồi {$revoked} phiên đăng nhập của {$target->name}.";

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'revoked' => $revoked]);
        }

        return redirect()->route('f01.security')->with('success', $message);
    }

    private function authenticatedStaff(): User
    {
        $this->requireRoles(array_keys(RbacService::SYSTEM_ROLES));
        $user = Auth::guard('web')->user();
        abort_unless($user instanceof User, 403, 'Không xác định được tài khoản nhân viên.');

        return $user;
    }
}
