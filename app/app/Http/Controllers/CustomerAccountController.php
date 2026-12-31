<?php

namespace App\Http\Controllers;

use App\Domains\System\Services\F01_Auth\LoginAttemptService;
use App\Models\Customer;
use App\Support\OrderLedger;
use App\Support\ShopSettings;
use App\Support\TurnstileCaptcha;
use App\Support\Website;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\View\View;
use Throwable;

/**
 * Customer accounts on the website (SRS A08): sign up, sign in, password reset, profile, order history,
 * favourite dishes, marketing consent and account deletion. A customer only ever sees their own data.
 *
 * Customers use their own "customer" guard. Never call the parent audit() helper here: on these pages the
 * default guard is the customer one, so Auth::id() would be a customer id, not a staff user.
 */
class CustomerAccountController extends Controller
{
    /** How many of the latest orders the account page lists. */
    private const ORDER_HISTORY = 30;

    /**
     * Website pages a customer may be sent back to after signing in (the cart, a dish, a booking...).
     * Other sites, staff screens and the sign-in pages themselves never match.
     */
    private const RETURN_PAGES = '#^/(?:gioi-thieu|menu(?:/\d+)?|gio-hang|don/[A-Za-z0-9]+|dat-ban(?:/[A-Za-z0-9-]+)?|tin-tuc(?:/[A-Za-z0-9-]+)?|hoi-dap|chinh-sach/[A-Za-z0-9-]+|danh-gia|lien-he|tai-khoan)/?$#';

    /** Vietnamese wording for the errors of the account forms. */
    private const MESSAGES = [
        'required' => 'Vui lòng nhập :attribute.',
        'string' => ':Attribute chưa hợp lệ.',
        'boolean' => ':Attribute chưa hợp lệ.',
        'max' => ':Attribute dài quá :max ký tự.',
        'min' => ':Attribute cần ít nhất :min ký tự.',
        'confirmed' => 'Hai lần nhập :attribute chưa khớp nhau.',
        'prohibited' => 'Biểu mẫu chưa gửi được. Hãy tải lại trang rồi thử lại.',
        'email.email' => 'Email chưa đúng định dạng.',
        'email.unique' => 'Email này đã có tài khoản. Hãy đăng nhập hoặc đặt lại mật khẩu.',
        'phone.regex' => 'Số điện thoại chưa đúng.',
        'terms.accepted' => 'Hãy đồng ý điều khoản sử dụng và chính sách bảo mật.',
    ];

    private const ATTRIBUTES = [
        'name' => 'họ và tên', 'email' => 'email', 'phone' => 'số điện thoại', 'password' => 'mật khẩu',
        'current_password' => 'mật khẩu hiện tại', 'token' => 'mã đặt lại mật khẩu', 'terms' => 'điều khoản',
        'marketing_email' => 'lựa chọn nhận tin', 'website' => 'ô website',
    ];

    private const PHONE_RULE = ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9 .]{8,15}$/'];

    public function registerPage(Request $request): View
    {
        return view('site.account.register', ['next' => $this->comingFrom($request)]);
    }

    public function register(Request $request): RedirectResponse
    {
        if (! TurnstileCaptcha::verify($request)) {
            return back()->withErrors(['captcha' => TurnstileCaptcha::errorMessage()])->onlyInput('name', 'email', 'phone', 'terms', 'marketing_email', 'next');
        }
        $this->lowercaseEmail($request);
        $data = $request->validate([
            'name' => 'required|string|max:80',
            'email' => 'required|email|max:160|unique:customers,email',
            'phone' => self::PHONE_RULE,
            'password' => ['required', 'confirmed', PasswordRule::min(8)],
            'terms' => 'accepted',
            'marketing_email' => 'nullable|boolean',
            'website' => 'prohibited',
        ], self::MESSAGES, self::ATTRIBUTES);
        $marketing = $request->boolean('marketing_email');
        $customer = Customer::create([
            'name' => $data['name'], 'email' => $data['email'], 'phone' => $data['phone'] ?? null,
            'password' => $data['password'], 'terms_accepted_at' => now(),
            'marketing_email' => $marketing, 'marketing_sms' => false, 'marketing_consent_at' => $marketing ? now() : null,
        ]);
        if ($marketing) {
            $this->recordConsent($customer, 'đăng ký tài khoản');
        }
        Auth::guard('customer')->login($customer);
        $request->session()->regenerate();

        return $this->afterSignIn($request)->with('guest_notice', 'Đã tạo tài khoản. Chào mừng bạn!');
    }

    public function loginPage(Request $request): View
    {
        return view('site.account.login', ['next' => $this->comingFrom($request)]);
    }

    public function login(Request $request, LoginAttemptService $attempts): RedirectResponse
    {
        if (! TurnstileCaptcha::verify($request)) {
            return back()->withErrors(['captcha' => TurnstileCaptcha::errorMessage()])->onlyInput('email', 'remember', 'next');
        }
        $this->lowercaseEmail($request);
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string'], self::MESSAGES, self::ATTRIBUTES);
        $customer = DB::table('customers')->where('email', $data['email'])->first();
        if ($customer && $customer->merged_into_id !== null) {
            return back()->withErrors([
                'email' => 'Hồ sơ này đã được hợp nhất vào tài khoản chính. Vui lòng đăng nhập bằng tài khoản chính.',
            ])->onlyInput('email', 'remember', 'next');
        }
        if ($customer && $customer->password === null) {
            return back()->withErrors([
                'email' => 'Tài khoản chưa thiết lập mật khẩu đăng nhập. Vui lòng dùng Quên mật khẩu để kích hoạt.',
            ])->onlyInput('email', 'remember', 'next');
        }
        // While an account is temporarily locked even the right password is refused, so guessing on teaches nothing.
        $lockedUntil = $customer ? $attempts->lockedUntil($customer) : null;
        if ($lockedUntil === null && ! Auth::guard('customer')->attempt(['email' => $data['email'], 'password' => $data['password']], $request->boolean('remember'))) {
            $lockedUntil = $customer ? $attempts->countCustomerFailure((int) $customer->id, $request->userAgent()) : null;
            if ($lockedUntil === null) {
                return back()->withErrors(['email' => 'Email hoặc mật khẩu chưa đúng.'])->onlyInput('email', 'remember', 'next');
            }
        }
        if ($lockedUntil !== null) {
            return back()->withErrors([
                'email' => LoginAttemptService::lockedMessage($lockedUntil, 'bấm "Quên mật khẩu?" để đặt mật khẩu mới, hoặc nhờ quán mở khóa'),
            ])->onlyInput('email', 'remember', 'next');
        }
        $attempts->clearCustomer((int) Auth::guard('customer')->id());
        $request->session()->regenerate();

        return $this->afterSignIn($request);
    }

    /**
     * Sign out of the website (SRS A08.03). A staff sign-in in the same browser is left alone.
     */
    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('customer')->logout();
        $request->session()->regenerate(true);

        return redirect()->route('site.home');
    }

    public function forgotPage(): View
    {
        return view('site.account.forgot');
    }

    /**
     * Send a reset link. The answer is the same whether or not the email has an account (SRS A08.04).
     */
    public function forgot(Request $request): RedirectResponse
    {
        if (! TurnstileCaptcha::verify($request)) {
            return back()->withErrors(['captcha' => TurnstileCaptcha::errorMessage()])->onlyInput('email');
        }
        $this->lowercaseEmail($request);
        $data = $request->validate(['email' => 'required|email|max:160'], self::MESSAGES, self::ATTRIBUTES);
        try {
            Password::broker('customers')->sendResetLink(['email' => $data['email']]);
        } catch (Throwable $exception) {
            // A mail server problem must not tell anyone whether the account exists.
            report($exception);
        }

        return back()->with('guest_notice', 'Nếu email này có tài khoản, quán đã gửi liên kết đặt lại mật khẩu. Hãy kiểm tra hộp thư.');
    }

    public function resetPage(Request $request, string $token): View
    {
        $email = $request->query('email');

        return view('site.account.reset', ['token' => $token, 'email' => is_string($email) ? $email : '']);
    }

    /**
     * Choose a new password with the emailed link. The link works once, and asking for a new one voids the old one.
     */
    public function reset(Request $request, LoginAttemptService $attempts): RedirectResponse
    {
        $this->lowercaseEmail($request);
        $data = $request->validate([
            'token' => 'required|string',
            'email' => 'required|email',
            'password' => ['required', 'confirmed', PasswordRule::min(8)],
        ], self::MESSAGES, self::ATTRIBUTES);
        $status = Password::broker('customers')->reset(
            ['email' => $data['email'], 'password' => $data['password'], 'password_confirmation' => $request->input('password_confirmation'), 'token' => $data['token']],
            function (Customer $customer, string $password) use ($attempts): void {
                // A new remember token also signs out devices that were kept signed in.
                $customer->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
                $attempts->clearCustomer($customer->id);
                event(new PasswordReset($customer));
            },
        );
        if ($status !== Password::PASSWORD_RESET) {
            return back()->withErrors(['email' => 'Liên kết đặt lại mật khẩu không hợp lệ hoặc đã hết hạn.'])->onlyInput('email');
        }

        return redirect()->route('customer.login')->with('guest_notice', 'Đã đổi mật khẩu. Hãy đăng nhập lại.');
    }

    /**
     * The account page: the customer's own orders, bookings and favourite dishes (SRS A08.11, A08.12, A08.17).
     */
    public function account(): Response
    {
        $customer = Auth::guard('customer')->user();
        $orders = DB::table('orders')->where('customer_id', $customer->id)->orderByDesc('id')->limit(self::ORDER_HISTORY)->get();
        $orderIds = $orders->pluck('id');
        // Price of the dishes still in each order, so an order the counter has not accepted yet does not show 0 ₫.
        $itemTotals = DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
            ->whereIn('b.order_id', $orderIds)->where('i.status', '!=', 'cancelled')
            ->groupBy('b.order_id')->selectRaw('b.order_id as order_id, SUM(i.line_total) as total')->pluck('total', 'order_id');
        $batchStatuses = DB::table('order_batches')->whereIn('order_id', $orderIds)->orderBy('id')->get(['order_id', 'status'])
            ->groupBy('order_id')->map(fn ($batches) => $batches->first()->status);
        foreach ($orders as $order) {
            $order->items_total = (int) ($itemTotals[$order->id] ?? 0);
            $order->batch_status = $batchStatuses[$order->id] ?? null;
            // Accepted orders have a real bill (discounts, payments, refunds); the others only the dishes' price.
            $order->summary = $order->batch_status === 'confirmed' ? OrderLedger::summary($order) : null;
        }
        $favoriteIds = DB::table('customer_favorites')->where('customer_id', $customer->id)->pluck('product_id');
        $favorites = $favoriteIds->isEmpty() ? collect() : Website::menuProducts()->whereIn('id', $favoriteIds)->values();
        $reservations = DB::table('reservations')->where('customer_id', $customer->id)->orderByDesc('reserved_at')->limit(10)->get();
        $loyalty = DB::table('customer_loyalty')->where('customer_id', $customer->id)->first();
        $availableVouchers = DB::table('marketing_vouchers')
            ->where('active', true)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>=', now()))
            ->orderBy('code')->limit(20)->get();

        // Personal page: never keep it in a shared browser's cache, so Back after signing out shows nothing.
        return response()->view('site.account.show', [
            'customer' => $customer, 'orders' => $orders, 'orderLimit' => self::ORDER_HISTORY,
            'favorites' => $favorites, 'reservations' => $reservations,
            'loyalty' => $loyalty, 'availableVouchers' => $availableVouchers,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $customer = Auth::guard('customer')->user();
        $data = $request->validate([
            'name' => 'required|string|max:80',
            'phone' => self::PHONE_RULE,
        ], self::MESSAGES, self::ATTRIBUTES);
        $phone = $data['phone'] ?? null;
        $smsLost = $phone === null && $customer->marketing_sms;
        $customer->update(['name' => $data['name'], 'phone' => $phone] + ($smsLost ? [
            // No phone left to text: SMS offers stop too.
            'marketing_sms' => false, 'marketing_consent_at' => $customer->marketing_email ? $customer->marketing_consent_at : null,
        ] : []));
        if ($smsLost) {
            $this->recordConsent($customer, 'xóa số điện thoại');
        }

        return back()->with('guest_notice', $smsLost ? 'Đã lưu thông tin cá nhân. Không còn số điện thoại nên quán ngừng gửi tin SMS.' : 'Đã lưu thông tin cá nhân.');
    }

    /**
     * Change the password after typing the current one (SRS A08.09).
     */
    public function changePassword(Request $request, LoginAttemptService $attempts): RedirectResponse
    {
        $customer = Auth::guard('customer')->user();
        $data = $request->validate([
            'current_password' => 'required|string',
            'password' => ['required', 'confirmed', PasswordRule::min(8)],
        ], self::MESSAGES, self::ATTRIBUTES);
        if (! Hash::check($data['current_password'], $customer->password)) {
            return back()->withErrors(['current_password' => 'Mật khẩu hiện tại chưa đúng.']);
        }
        // A new remember token signs out other devices that were kept signed in.
        $customer->forceFill(['password' => $data['password'], 'remember_token' => Str::random(60)])->save();
        $attempts->clearCustomer($customer->id);
        $request->session()->regenerate();

        return back()->with('guest_notice', 'Đã đổi mật khẩu.');
    }

    /**
     * Turn marketing messages on or off per channel (SRS A08.19). marketing_consent_at keeps when the latest yes
     * was given, and every change is written to the audit log as proof of consent.
     */
    public function consent(Request $request): RedirectResponse
    {
        $customer = Auth::guard('customer')->user();
        $email = $request->boolean('marketing_email');
        $sms = $request->boolean('marketing_sms');
        if ($sms && blank($customer->phone)) {
            return back()->withErrors(['marketing_sms' => 'Hãy thêm số điện thoại ở mục Thông tin cá nhân trước khi chọn nhận tin qua SMS.']);
        }
        $newYes = ($email && ! $customer->marketing_email) || ($sms && ! $customer->marketing_sms);
        $changed = $email !== (bool) $customer->marketing_email || $sms !== (bool) $customer->marketing_sms;
        $customer->update([
            'marketing_email' => $email, 'marketing_sms' => $sms,
            'marketing_consent_at' => ($email || $sms) ? ($newYes ? now() : ($customer->marketing_consent_at ?? now())) : null,
        ]);
        if ($changed) {
            $this->recordConsent($customer, 'trang tài khoản');
        }

        return back()->with('guest_notice', ($email || $sms) ? 'Đã lưu lựa chọn nhận tin.' : 'Đã tắt nhận tin khuyến mãi.');
    }

    public function sendEmailVerification(Request $request): RedirectResponse
    {
        $customer = Auth::guard('customer')->user();
        if ($customer->email_verified_at !== null) {
            return back()->with('guest_notice', 'Email đã được xác minh.');
        }
        if ($customer->email_verification_sent_at && now()->diffInSeconds($customer->email_verification_sent_at) < 60) {
            return back()->withErrors(['email_verify' => 'Vui lòng đợi ít nhất 60 giây trước khi gửi mã mới.']);
        }
        $code = (string) random_int(100000, 999999);
        $customer->update([
            'email_verification_code_hash' => Hash::make($code),
            'email_verification_sent_at' => now(),
        ]);
        try {
            $shop = ShopSettings::get('shop_name');
            Mail::raw("Mã xác minh email {$shop} của bạn là: {$code}\nMã có hiệu lực 10 phút.", fn ($message) => $message->to($customer->email)->subject("Xác minh email - {$shop}"));
        } catch (Throwable $exception) {
            report($exception);
            return back()->withErrors(['email_verify' => 'Chưa gửi được email. Hãy kiểm tra cấu hình hộp thư của quán.']);
        }

        return back()->with('guest_notice', 'Đã gửi mã xác minh 6 số đến email của bạn.');
    }

    public function verifyEmail(Request $request): RedirectResponse
    {
        $customer = Auth::guard('customer')->user();
        $data = $request->validate(['email_code' => 'required|digits:6']);
        if (! $customer->email_verification_code_hash || ! $customer->email_verification_sent_at
            || now()->diffInMinutes($customer->email_verification_sent_at) >= 10
            || ! Hash::check($data['email_code'], $customer->email_verification_code_hash)) {
            return back()->withErrors(['email_code' => 'Mã xác minh không đúng hoặc đã hết hạn.']);
        }
        $customer->update([
            'email_verified_at' => now(),
            'email_verification_code_hash' => null,
            'email_verification_sent_at' => null,
        ]);

        return back()->with('guest_notice', 'Đã xác minh email thành công.');
    }

    public function toggleFavorite(int $productId): RedirectResponse
    {
        $customer = Auth::guard('customer')->user();
        abort_unless(DB::table('products')->where('id', $productId)->where('is_demo', false)->exists(), 404);
        $query = DB::table('customer_favorites')->where('customer_id', $customer->id)->where('product_id', $productId);
        if ($query->exists()) {
            $query->delete();
            $message = 'Đã bỏ khỏi món yêu thích.';
        } else {
            DB::table('customer_favorites')->insertOrIgnore(['customer_id' => $customer->id, 'product_id' => $productId, 'created_at' => now()]);
            $message = 'Đã thêm vào món yêu thích.';
        }

        return back()->with('guest_notice', $message);
    }

    /**
     * Delete the account after re-entering the password (SRS A08.20). Sales records are kept, but no longer carry
     * the customer's name, phone or email. While an order is still being made or a booking is still ahead, the
     * shop needs the contact details, so the customer finishes or cancels those first.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $customer = Auth::guard('customer')->user();
        $request->validate(['password' => 'required|string'], self::MESSAGES, self::ATTRIBUTES);
        if (! Hash::check((string) $request->input('password'), $customer->password)) {
            return back()->withErrors(['password' => 'Mật khẩu chưa đúng.']);
        }
        $openOrder = DB::table('orders')->where('customer_id', $customer->id)->where('status', 'open')->exists();
        $upcomingBooking = DB::table('reservations')->where('customer_id', $customer->id)
            ->whereIn('status', ['pending', 'confirmed'])->where('reserved_at', '>=', now())->exists();
        if ($openOrder || $upcomingBooking) {
            return back()->withErrors(['account' => 'Bạn còn đơn chưa xong hoặc lịch đặt bàn sắp tới. Hãy nhận món hoặc hủy đơn, hủy lịch đặt bàn, rồi xóa tài khoản.']);
        }
        // Sign out first: signing out saves a fresh remember token on the customer row, and doing that after the
        // delete would write the row back.
        Auth::guard('customer')->logout();
        DB::transaction(function () use ($customer) {
            $gone = 'Khách đã xóa tài khoản';
            DB::table('orders')->where('customer_id', $customer->id)->update(['contact_name' => $gone, 'contact_phone' => null, 'customer_id' => null]);
            DB::table('reservations')->where('customer_id', $customer->id)->update(['customer_id' => null, 'name' => $gone, 'phone' => '', 'email' => null, 'note' => null]);
            DB::table('reviews')->where('customer_id', $customer->id)->update(['customer_id' => null, 'author_name' => 'Khách hàng']);
            DB::table('customer_favorites')->where('customer_id', $customer->id)->delete();
            DB::table('customer_addresses')->where('customer_id', $customer->id)->delete();
            DB::table('customer_password_reset_tokens')->where('email', $customer->email)->delete();
            $this->auditCustomer('customer.deleted', $customer->id);
            $customer->delete();
        });
        $request->session()->regenerate(true);

        return redirect()->route('site.home')->with('guest_notice', 'Đã xóa tài khoản của bạn.');
    }

    /**
     * The website page the customer opened the sign-in page from, to go back there afterwards.
     */
    private function comingFrom(Request $request): ?string
    {
        foreach ([$request->query('next'), $request->headers->get('referer'), $request->session()->previousUrl()] as $url) {
            $path = $this->returnPath($request, $url);
            if ($path !== null) {
                return $path;
            }
        }

        return null;
    }

    /**
     * After signing in or up, go back to the website page the customer came from (a `next` path from the form,
     * or the page that sent them to sign in), else to the account page. Only same-site website pages count,
     * so a crafted link cannot send anyone to another site or to a staff screen.
     */
    private function afterSignIn(Request $request): RedirectResponse
    {
        $session = $request->session();
        $target = $this->returnPath($request, $request->input('next')) ?? $this->returnPath($request, $session->get('url.intended'));
        if ($target === null) {
            // Anything else waiting in url.intended (a staff screen) stays for the staff sign-in.
            return redirect()->route('customer.account');
        }
        $session->put('url.intended', $target);

        return redirect()->intended(route('customer.account'));
    }

    /**
     * A path of this website that is safe to send the customer back to, such as "/gio-hang?x=1", or null.
     * A full URL counts only when it points at this same site.
     */
    private function returnPath(Request $request, mixed $url): ?string
    {
        if (! is_string($url) || $url === '' || strlen($url) > 300 || preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1) {
            return null;
        }
        if (! str_starts_with($url, '/')) {
            $parts = parse_url($url);
            $host = ($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
            if (! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || isset($parts['user'])
                || strcasecmp($host, $request->getHttpHost()) !== 0) {
                return null;
            }
            $url = ($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
            $base = $request->getBaseUrl();
            if ($base !== '' && str_starts_with($url, $base.'/')) {
                $url = substr($url, strlen($base));
            }
        }
        $url = explode('#', $url, 2)[0];

        return preg_match(self::RETURN_PAGES, explode('?', $url, 2)[0]) === 1 ? $url : null;
    }

    /**
     * Keep proof of the customer's marketing choice per channel: what, when and from where (SRS A08.19, BR-05).
     */
    private function recordConsent(Customer $customer, string $source): void
    {
        $this->auditCustomer('customer.consent', $customer->id, [
            'marketing_email' => (bool) $customer->marketing_email, 'marketing_sms' => (bool) $customer->marketing_sms, 'source' => $source,
        ]);
    }

    /**
     * An audit entry about a customer, made by the customer (no staff user).
     *
     * @param  array<string, mixed>  $details
     */
    private function auditCustomer(string $action, int $customerId, array $details = []): void
    {
        DB::table('audit_logs')->insert([
            'user_id' => null, 'action' => $action, 'subject_type' => 'customer', 'subject_id' => $customerId,
            'details' => json_encode($details, JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
