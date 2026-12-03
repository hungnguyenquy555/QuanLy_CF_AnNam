<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\StaffRoles;
use App\Support\Totp;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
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

        return view('account.two-factor', compact('user', 'qrSvg', 'secret', 'remainingCodes'));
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
        if (! $this->acceptSecondFactor($user, (string) $request->input('code'))) {
            return back()->withErrors(['code' => 'Mã xác thực hoặc mã khôi phục không đúng.']);
        }
        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_step' => null])->save();
        $this->audit('user.two_factor_disabled', 'user', $user->id);

        return redirect()->route('account.two-factor')->with('success', 'Đã tắt xác thực 2 lớp.');
    }

    public function challengePage(Request $request): View|RedirectResponse
    {
        if (! $this->pendingUser($request)) {
            return redirect()->route('login')->withErrors(['email' => 'Phiên đăng nhập đã hết hạn. Hãy đăng nhập lại.']);
        }

        return view('auth.two-factor-challenge');
    }

    public function challenge(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => 'required|string|max:12']);
        $user = $this->pendingUser($request);
        if (! $user) {
            return redirect()->route('login')->withErrors(['email' => 'Phiên đăng nhập đã hết hạn. Hãy đăng nhập lại.']);
        }
        if (! $this->acceptSecondFactor($user, $data['code'])) {
            $this->auditFor($user->id, 'auth.two_factor_failed', $user->id);

            return back()->withErrors(['code' => 'Mã xác thực không đúng hoặc đã được dùng.']);
        }
        $request->session()->forget('two_factor.pending');
        Auth::login($user);
        $request->session()->regenerate();
        $this->audit('auth.login', 'user', $user->id, ['two_factor' => true]);

        return redirect()->intended(StaffRoles::home($user->role));
    }

    /**
     * Accept a fresh authenticator code (never the same time step twice) or burn one recovery code.
     */
    private function acceptSecondFactor(User $user, string $code): bool
    {
        $secret = Crypt::decryptString($user->two_factor_secret);
        $step = Totp::verify($secret, $code, $user->two_factor_last_step !== null ? (int) $user->two_factor_last_step : null);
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
