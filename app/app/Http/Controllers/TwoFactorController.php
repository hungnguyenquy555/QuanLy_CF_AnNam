<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\StaffRoles;
use App\Support\Totp;
use App\Support\TwoFactorEmail;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\View\View;

class TwoFactorController extends Controller
{
    /**
     * Minutes a password-verified sign-in may wait for its second factor.
     */
    public const CHALLENGE_MINUTES = 5;

    /**
     * Set-up page: QR code for a new secret, or status and turn-off form when already on.
     */
    public function setupPage(Request $request): View
    {
        $user = $request->user();
        $qrSvg = null;
        $secret = null;
        if ($user->two_factor_confirmed_at === null) {
            $secret = $request->session()->get('two_factor.setup_secret');
            if (! $secret) {
                $secret = Totp::generateSecret();
                $request->session()->put('two_factor.setup_secret', $secret);
            }
            $uri = Totp::provisioningUri($secret, $user->email, (string) config('app.name', 'Cafe'));
            $qrSvg = preg_replace('/^<\?xml[^>]*>\s*/', '', (new SvgWriter)->write(new QrCode(data: $uri, size: 220, margin: 8))->getString());
        }
        $remainingCodes = count(json_decode($user->two_factor_recovery_codes ?? '[]', true) ?: []);

        $emailConfigured = TwoFactorEmail::configured();

        return view('account.two-factor', compact('user', 'qrSvg', 'secret', 'remainingCodes', 'emailConfigured'));
    }

    public function enable(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => 'required|string|max:10']);
        $user = User::findOrFail(Auth::id());
        abort_if($user->two_factor_confirmed_at !== null, 409, 'Xác thực 2 lớp đã được bật.');
        $secret = $request->session()->get('two_factor.setup_secret');
        abort_unless($secret, 409, 'Phiên cài đặt đã hết hạn. Hãy quét lại mã QR.');
        $step = Totp::verify($secret, $data['code']);
        if ($step === null) {
            return back()->withErrors(['code' => 'Mã xác thực không đúng hoặc đã hết hạn. Hãy kiểm tra giờ trên điện thoại.']);
        }
        $recoveryCodes = collect(range(1, 8))->map(fn () => Str::upper(Str::random(4).'-'.Str::random(4)))->all();
        $user->forceFill([
            'two_factor_secret' => Crypt::encryptString($secret),
            'two_factor_recovery_codes' => json_encode(array_map(fn (string $code) => hash('sha256', $code), $recoveryCodes)),
            'two_factor_confirmed_at' => now(),
            'two_factor_last_step' => $step,
        ])->save();
        $request->session()->forget('two_factor.setup_secret');
        $this->audit('user.two_factor_enabled', 'user', $user->id);

        return redirect()->route('account.two-factor')
            ->with('success', 'Đã bật xác thực 2 lớp. Hãy cất các mã khôi phục dưới đây ở nơi an toàn; mỗi mã chỉ dùng được một lần.')
            ->with('recovery_codes', $recoveryCodes);
    }

    public function disable(Request $request): RedirectResponse
    {
        $request->validate(['current_password' => 'required|current_password', 'code' => 'required|string|max:12']);
        $user = User::findOrFail(Auth::id());
        abort_if($user->two_factor_confirmed_at === null, 409, 'Xác thực 2 lớp chưa được bật.');
        if (! $this->acceptEmailCode($request, $user, (string) $request->input('code')) && ! $this->acceptSecondFactor($user, (string) $request->input('code'))) {
            return back()->withErrors(['code' => 'Mã xác thực hoặc mã khôi phục không đúng.']);
        }
        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_step' => null, 'two_factor_email' => null, 'two_factor_email_verified_at' => null])->save();
        $request->session()->forget('two_factor.email_pending');
        $this->audit('user.two_factor_disabled', 'user', $user->id);

        return redirect()->route('account.two-factor')->with('success', 'Đã tắt xác thực 2 lớp.');
    }

    public function challengePage(Request $request): View|RedirectResponse
    {
        if (! $this->pendingUser($request)) {
            return redirect()->route('login')->withErrors(['email' => 'Phiên đăng nhập đã hết hạn. Hãy đăng nhập lại.']);
        }

        $user = $this->pendingUser($request);
        $otpEmail = $user->two_factor_email_verified_at && TwoFactorEmail::configured() ? TwoFactorEmail::masked($user->two_factor_email) : null;

        return view('auth.two-factor-challenge', compact('otpEmail'));
    }

    public function sendEmailVerification(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'otp_email' => 'required|email:rfc|max:190',
            'current_password' => 'required|current_password',
            'code' => 'nullable|string|max:12',
        ]);
        $user = $request->user();
        if (! TwoFactorEmail::configured()) {
            return back()->withInput($request->only('otp_email'))->withErrors(['otp_email' => 'Chưa có hộp thư gửi mã. Chủ quán vào Cấu hình quán › Hộp thư gửi mã để thêm Gmail của quán, rồi gửi lại mã.']);
        }
        if ($user->two_factor_confirmed_at !== null && ! $this->acceptEmailCode($request, $user, $data['code'] ?? '') && ! $this->acceptSecondFactor($user, $data['code'] ?? '')) {
            return back()->withErrors(['code' => 'Mã xác thực hoặc mã khôi phục không đúng.']);
        }
        $request->session()->forget('two_factor.email_pending');
        $code = (string) random_int(100000, 999999);
        if (! TwoFactorEmail::send($data['otp_email'], $code)) {
            return back()->withInput($request->only('otp_email'))->withErrors(['otp_email' => 'Chưa gửi được email. Kiểm tra cấu hình hộp thư trên máy chủ.']);
        }
        $request->session()->put('two_factor.email_pending', [
            'user_id' => $user->id, 'email' => $data['otp_email'], 'hash' => Hash::make($code),
            'expires' => now()->addMinutes(10)->timestamp, 'attempts' => 0,
        ]);

        return back()->with('success', 'Đã gửi mã xác nhận đến '.TwoFactorEmail::masked($data['otp_email']).'. Kiểm tra cả mục Thư rác.');
    }

    public function verifyEmail(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => 'required|digits:6']);
        $pending = $request->session()->get('two_factor.email_pending');
        if (! is_array($pending) || ($pending['user_id'] ?? null) !== $request->user()->id || $pending['expires'] < now()->timestamp || $pending['attempts'] >= 5) {
            $request->session()->forget('two_factor.email_pending');

            return back()->withErrors(['code' => 'Mã đã hết hạn. Hãy gửi mã mới.']);
        }
        $pending['attempts']++;
        $request->session()->put('two_factor.email_pending', $pending);
        if (! Hash::check($data['code'], $pending['hash'])) {
            return back()->withErrors(['code' => 'Mã xác nhận không đúng.']);
        }
        $user = $request->user();
        $recoveryCodes = [];
        if ($user->two_factor_confirmed_at === null) {
            $recoveryCodes = collect(range(1, 8))->map(fn () => Str::upper(Str::random(4).'-'.Str::random(4)))->all();
            $user->forceFill([
                'two_factor_confirmed_at' => now(),
                'two_factor_recovery_codes' => json_encode(array_map(fn (string $code) => hash('sha256', $code), $recoveryCodes)),
            ]);
        }
        $user->forceFill(['two_factor_email' => $pending['email'], 'two_factor_email_verified_at' => now()])->save();
        $request->session()->forget('two_factor.email_pending');
        $this->audit('user.two_factor_email_verified', 'user', $user->id);

        return back()->with('success', 'Đã bật nhận mã xác thực qua email.')->with('recovery_codes', $recoveryCodes);
    }

    public function removeEmail(Request $request): RedirectResponse
    {
        $data = $request->validate(['current_password' => 'required|current_password', 'code' => 'required|string|max:12']);
        $user = $request->user();
        abort_unless($user->two_factor_email_verified_at !== null, 409);
        if (! $user->two_factor_secret) {
            return back()->withErrors(['code' => 'Email là phương thức duy nhất. Hãy dùng mục Tắt xác thực 2 lớp nếu muốn ngừng sử dụng.']);
        }
        if (! $this->acceptSecondFactor($user, $data['code'])) {
            return back()->withErrors(['code' => 'Mã xác thực hoặc mã khôi phục không đúng.']);
        }
        $user->forceFill(['two_factor_email' => null, 'two_factor_email_verified_at' => null])->save();
        $this->audit('user.two_factor_email_removed', 'user', $user->id);

        return back()->with('success', 'Đã tắt nhận mã qua email.');
    }

    /**
     * A signed-in user whose second factor is email gets a code to confirm a change (new email, turning off).
     * Without this, an email-only user could only confirm with a recovery code.
     */
    public function sendAccountEmailCode(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($user->two_factor_email_verified_at === null || ! $user->two_factor_email) {
            return back()->withErrors(['code' => 'Tài khoản chưa có email nhận mã đã xác nhận.']);
        }
        if ($request->session()->get('two_factor.email_sent_at', 0) > now()->subMinute()->timestamp) {
            return back()->withErrors(['code' => 'Vui lòng đợi một phút trước khi gửi lại mã.']);
        }
        $code = (string) random_int(100000, 999999);
        if (! TwoFactorEmail::send($user->two_factor_email, $code)) {
            return back()->withErrors(['code' => 'Chưa gửi được email. Bạn có thể dùng mã khôi phục.']);
        }
        $request->session()->put('two_factor.email_code', ['user_id' => $user->id, 'hash' => Hash::make($code), 'expires' => now()->addMinutes(10)->timestamp, 'attempts' => 0]);
        $request->session()->put('two_factor.email_sent_at', now()->timestamp);

        return back()->with('success', 'Đã gửi mã 6 số đến '.TwoFactorEmail::masked($user->two_factor_email).'. Mã dùng được trong 10 phút; kiểm tra cả mục Thư rác.');
    }

    public function sendChallengeEmail(Request $request): RedirectResponse
    {
        $user = $this->pendingUser($request);
        if (! $user) {
            return redirect()->route('login');
        }
        abort_unless($user->two_factor_email_verified_at !== null && $user->two_factor_email, 404);
        $rateLimitKey = 'two-factor-email:'.$user->id;
        if (RateLimiter::tooManyAttempts($rateLimitKey, 3)) {
            return back()->withErrors(['code' => 'Đã gửi quá nhiều mã. Hãy thử lại sau vài phút.']);
        }
        if ($request->session()->get('two_factor.email_sent_at', 0) > now()->subMinute()->timestamp) {
            return back()->withErrors(['code' => 'Vui lòng đợi một phút trước khi gửi lại mã.']);
        }
        $code = (string) random_int(100000, 999999);
        if (! TwoFactorEmail::send($user->two_factor_email, $code)) {
            return back()->withErrors(['code' => 'Chưa gửi được email. Bạn có thể dùng ứng dụng xác thực hoặc mã khôi phục.']);
        }
        RateLimiter::hit($rateLimitKey, 300);
        $request->session()->put('two_factor.email_code', ['user_id' => $user->id, 'hash' => Hash::make($code), 'expires' => now()->addMinutes(10)->timestamp, 'attempts' => 0]);
        $request->session()->put('two_factor.email_sent_at', now()->timestamp);

        return back()->with('success', 'Đã gửi mã đến email '.TwoFactorEmail::masked($user->two_factor_email).'. Kiểm tra cả mục Thư rác.');
    }

    public function challenge(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => 'required|string|max:12']);
        $user = $this->pendingUser($request);
        if (! $user) {
            return redirect()->route('login')->withErrors(['email' => 'Phiên đăng nhập đã hết hạn. Hãy đăng nhập lại.']);
        }
        if (! $this->acceptEmailCode($request, $user, $data['code']) && ! $this->acceptSecondFactor($user, $data['code'])) {
            $this->auditFor($user->id, 'auth.two_factor_failed', $user->id, $this->signInSource($request));

            return back()->withErrors(['code' => 'Mã xác thực không đúng hoặc đã được dùng.']);
        }
        $request->session()->forget(['two_factor.pending', 'two_factor.email_code', 'two_factor.email_sent_at']);
        Auth::login($user);
        $request->session()->regenerate();
        $this->recordSignIn($request, $user->id, ['two_factor' => true]);

        return redirect()->intended(StaffRoles::home($user->role));
    }

    /**
     * Accept a fresh authenticator code (never the same time step twice) or burn one recovery code.
     */
    private function acceptSecondFactor(User $user, string $code): bool
    {
        $secret = $user->two_factor_secret ? Crypt::decryptString($user->two_factor_secret) : null;
        $step = $secret ? Totp::verify($secret, $code, $user->two_factor_last_step !== null ? (int) $user->two_factor_last_step : null) : null;
        if ($step !== null) {
            $user->forceFill(['two_factor_last_step' => $step])->save();

            return true;
        }
        $hashes = json_decode($user->two_factor_recovery_codes ?? '[]', true) ?: [];
        $hash = hash('sha256', Str::upper(trim($code)));
        $index = array_search($hash, $hashes, true);
        if ($index === false) {
            return false;
        }
        unset($hashes[$index]);
        $user->forceFill(['two_factor_recovery_codes' => json_encode(array_values($hashes))])->save();
        $this->auditFor($user->id, 'auth.recovery_code_used', $user->id, ['remaining' => count($hashes)]);

        return true;
    }

    private function acceptEmailCode(Request $request, User $user, string $code): bool
    {
        $pending = $request->session()->get('two_factor.email_code');
        if (! is_array($pending) || ($pending['user_id'] ?? null) !== $user->id || $user->two_factor_email_verified_at === null || $pending['expires'] < now()->timestamp || $pending['attempts'] >= 5 || ! preg_match('/^\d{6}$/', $code)) {
            return false;
        }
        $pending['attempts']++;
        $request->session()->put('two_factor.email_code', $pending);
        if (! Hash::check($code, $pending['hash'])) {
            return false;
        }
        $request->session()->forget('two_factor.email_code');

        return true;
    }

    private function pendingUser(Request $request): ?User
    {
        $pending = $request->session()->get('two_factor.pending');
        if (! is_array($pending) || ($pending['expires'] ?? 0) < now()->timestamp) {
            return null;
        }
        $user = User::find($pending['id'] ?? 0);

        return $user && $user->active && $user->two_factor_confirmed_at !== null ? $user : null;
    }
}
