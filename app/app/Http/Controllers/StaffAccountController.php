<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\ShopMailbox;
use App\Support\ShopSettings;
use App\Support\StaffEmailVerification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Owner tools for staff accounts (rename, change email, archive) and staff email verification.
 */
class StaffAccountController extends Controller
{
    /**
     * Change a staff member's name and sign-in email. A new email must be verified again.
     */
    public function updateProfile(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner']);
        $staffMember = $this->manageableStaff($id);
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'email' => ['required', 'email:rfc', 'max:190', Rule::unique('users', 'email')->ignore($id)],
        ], [
            'email.unique' => 'Email này đã thuộc về một tài khoản khác.',
        ]);
        $data['email'] = strtolower(trim($data['email']));
        $data['name'] = trim($data['name']);
        $emailChanged = $data['email'] !== strtolower((string) $staffMember->email);
        if (! $emailChanged && $data['name'] === $staffMember->name) {
            return back()->with('success', 'Không có thay đổi nào cho '.$staffMember->name.'.');
        }
        $update = ['name' => $data['name'], 'email' => $data['email'], 'updated_at' => now()];
        if ($emailChanged) {
            // The old address proved nothing about the new one, so the new one has to be verified again.
            $update['email_verified_at'] = null;
            $update['remember_token'] = null;
        }
        DB::table('users')->where('id', $id)->update($update);
        $this->audit('user.profile_changed', 'user', $id, $this->changes($staffMember, ['name' => $data['name'], 'email' => $data['email']]));
        $message = 'Đã cập nhật thông tin của '.$data['name'].'.';
        if ($emailChanged) {
            $message .= StaffEmailVerification::send(User::findOrFail($id))
                ? ' Đã gửi link xác thực đến email mới.'
                : ' Email mới chưa được xác thực; cấu hình hộp thư gửi mã rồi bấm "Gửi link xác thực".';
        }

        return back()->with('success', $message);
    }

    /**
     * Remove a staff member from the list. The account is locked and archived, never hard-deleted,
     * so their orders, shifts and audit entries stay intact; the email is freed for a new account.
     */
    public function destroy(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner']);
        $staffMember = $this->manageableStaff($id);
        $request->validate(['current_password' => 'required|current_password'], [
            'current_password.required' => 'Nhập mật khẩu của bạn để xác nhận xóa.',
            'current_password.current_password' => 'Mật khẩu xác nhận không đúng.',
        ]);
        $openShift = DB::table('cash_shifts')->where('status', 'open')->where('opened_by', $id)->exists();
        if ($openShift) {
            return back()->withInput(['managing' => $id])->withErrors(['delete_'.$id => $staffMember->name.' đang mở ca két tiền. Chốt ca trước rồi mới xóa tài khoản.']);
        }
        DB::transaction(function () use ($staffMember, $id): void {
            DB::table('users')->where('id', $id)->update([
                'active' => false,
                'deleted_at' => now(),
                'email' => 'da-xoa-'.$id.'-'.now()->format('YmdHis').'@nhanvien.annam.invalid',
                'remember_token' => null,
                'updated_at' => now(),
            ]);
            $this->endSessionsOf($id);
            $this->audit('user.deleted', 'user', $id, ['name' => $staffMember->name, 'email' => $staffMember->email, 'role' => $staffMember->role]);
        });

        return back()->with('success', 'Đã xóa '.$staffMember->name.' khỏi danh sách nhân viên. Đơn hàng, ca làm và nhật ký cũ vẫn giữ tên người này.');
    }

    /**
     * Owner sends (or re-sends) the verification link to a staff member's email.
     */
    public function sendVerification(int $id): RedirectResponse
    {
        $this->role(['owner']);
        $this->manageableStaff($id);
        $user = User::findOrFail($id);
        if ($user->email_verified_at !== null) {
            return back()->with('success', 'Email của '.$user->name.' đã được xác thực.');
        }
        if (! ShopMailbox::configured()) {
            return back()->withInput(['managing' => $id])->withErrors(['verify_'.$id => 'Chưa có hộp thư gửi mã. Vào Cấu hình quán › Hộp thư gửi mã để thêm Gmail của quán.']);
        }
        if (! StaffEmailVerification::send($user)) {
            return back()->withInput(['managing' => $id])->withErrors(['verify_'.$id => 'Chưa gửi được email. Kiểm tra Gmail và mật khẩu ứng dụng ở Cấu hình quán › Hộp thư gửi mã.']);
        }
        $this->audit('user.email_verification_sent', 'user', $id);

        return back()->with('success', 'Đã gửi link xác thực đến '.$user->email.'. Link có hiệu lực '.StaffEmailVerification::LINK_HOURS.' giờ.');
    }

    /**
     * A signed-in staff member asks for their own verification link.
     */
    public function sendOwnVerification(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($user->email_verified_at !== null) {
            return back()->with('success', 'Email của bạn đã được xác thực.');
        }
        if (! StaffEmailVerification::send($user)) {
            return back()->withErrors(['email_verification' => 'Chưa gửi được email xác thực. Hãy báo chủ quán kiểm tra hộp thư gửi mã.']);
        }

        return back()->with('success', 'Đã gửi link xác thực đến '.$user->email.'. Mở email trên điện thoại và bấm vào link.');
    }

    /**
     * The link from the email. It is signed and expires, so it works without signing in (for example on a phone).
     */
    public function verify(Request $request, int $id, string $hash): View
    {
        $user = User::query()->whereKey($id)->whereNull('deleted_at')->first();
        // Checked here instead of by middleware, so an expired link shows a friendly page instead of a bare 403.
        $valid = $request->hasValidRelativeSignature() && $user !== null && hash_equals(StaffEmailVerification::hashFor($user), $hash);
        if ($valid && $user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
            $this->auditFor($user->id, 'user.email_verified', $user->id);
        }

        return view('auth.email-verified', ['valid' => $valid, 'name' => $user?->name]);
    }

    /**
     * Owner saves the shop's sending Gmail and app password.
     */
    public function saveMailbox(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $request->merge(['mail_app_password' => ShopMailbox::normalizeAppPassword((string) $request->input('mail_app_password'))]);
        $data = $request->validate([
            'mail_address' => ['required', 'email:rfc', 'max:190', 'regex:/@gmail\.com$/i'],
            'mail_app_password' => ['required', 'regex:/^[a-zA-Z]{16}$/'],
            'mailbox_current_password' => 'required|current_password',
        ], [
            'mail_address.regex' => 'Nhập địa chỉ Gmail (kết thúc bằng @gmail.com).',
            'mail_app_password.regex' => 'Mật khẩu ứng dụng của Gmail '.(trim((string) $request->input('mail_address')) ?: 'gửi mã').' phải gồm đúng 16 chữ cái a–z (bạn đã nhập '.mb_strlen((string) $request->input('mail_app_password')).' ký tự). Đây không phải mật khẩu đăng nhập Gmail: đăng nhập đúng Gmail đó rồi mở myaccount.google.com/apppasswords để tạo.',
            'mailbox_current_password.required' => 'Nhập mật khẩu An Nam Café của bạn để xác nhận.',
            'mailbox_current_password.current_password' => 'Ô 3 sai (bạn đã nhập '.mb_strlen((string) $request->input('mailbox_current_password')).' ký tự). Ô 3 là mật khẩu bạn gõ ở trang Đăng nhập An Nam Café với email '.$request->user()->email.', không phải mật khẩu Gmail hay mật khẩu ứng dụng. Bấm nút hình con mắt cạnh ô 3 để xem đã gõ đúng chưa, rồi dán lại mật khẩu ứng dụng vào ô 2.',
        ]);
        ShopMailbox::save($data['mail_address'], $data['mail_app_password']);
        $this->audit('settings.mailbox_saved', 'user', (int) $request->user()->id, ['address' => strtolower($data['mail_address'])]);

        $sent = ShopMailbox::sendText(
            $request->user()->email,
            'Thư thử từ '.$this->shopName(),
            "Hộp thư gửi mã của {$this->shopName()} đã hoạt động.\nTừ giờ mã xác thực và link xác thực email sẽ được gửi từ địa chỉ này."
        );

        return $sent
            ? back()->with('success', 'Đã lưu hộp thư gửi mã và gửi thư thử đến '.$request->user()->email.'. Mở hộp thư (cả mục Thư rác) để kiểm tra.')
            : back()->withErrors(['mail_address' => 'Đã lưu nhưng Gmail từ chối đăng nhập. Kiểm tra lại địa chỉ Gmail, đã bật Xác minh 2 bước và mật khẩu ứng dụng 16 chữ cái.']);
    }

    /**
     * Owner sends a test email to any address to check the mailbox.
     */
    public function testMailbox(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate(['test_email' => 'required|email:rfc|max:190']);
        if (! ShopMailbox::configured()) {
            return back()->withErrors(['test_email' => 'Chưa có hộp thư gửi mã. Lưu Gmail của quán trước.']);
        }
        $sent = ShopMailbox::sendText($data['test_email'], 'Thư thử từ '.$this->shopName(), "Đây là thư thử từ {$this->shopName()}. Hộp thư gửi mã đang hoạt động.");

        return $sent
            ? back()->with('success', 'Đã gửi thư thử đến '.$data['test_email'].'.')
            : back()->withErrors(['test_email' => 'Chưa gửi được thư thử. Kiểm tra lại Gmail và mật khẩu ứng dụng.']);
    }

    /**
     * Owner removes the saved mailbox.
     */
    public function clearMailbox(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        ShopMailbox::clear();
        $this->audit('settings.mailbox_cleared', 'user', (int) $request->user()->id);

        return back()->with('success', 'Đã xóa hộp thư gửi mã đã lưu.');
    }

    private function shopName(): string
    {
        return ShopSettings::get('shop_name') ?: 'An Nam Café';
    }

    /**
     * A cashier or barista account that is not archived. Owner accounts are never managed here.
     */
    private function manageableStaff(int $id): object
    {
        $staffMember = DB::table('users')->where('id', $id)->whereNull('deleted_at')->first();
        abort_unless($staffMember, 404);
        abort_if($staffMember->role === 'owner', 403);

        return $staffMember;
    }

    private function endSessionsOf(int $userId): void
    {
        if (config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $userId)->delete();
        }
    }
}
