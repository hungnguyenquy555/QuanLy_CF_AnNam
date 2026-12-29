<?php

namespace App\Http\Controllers;

use App\Support\ShopSettings;
use App\Support\TableGroup;
use App\Support\Website;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Table bookings (SRS A07 for guests, C07 core for the counter). A booking is a request until the shop confirms
 * it; seats are counted per time window so two parties cannot be confirmed into the same places.
 */
class ReservationController extends Controller
{
    public function staffStore(Request $request): RedirectResponse
    {
        $this->role(['owner', 'manager', 'cashier']);
        $data = $request->validate([
            'name' => 'required|string|max:80', 'phone' => 'required|string|max:20',
            'reserved_at' => 'required|date', 'guests' => 'required|integer|min:1|max:100',
            'area_id' => 'nullable|integer|exists:areas,id', 'note' => 'nullable|string|max:300',
            'staff_request_key' => 'required|uuid',
        ]);
        DB::transaction(function () use ($data) {
            if (DB::table('reservations')->where('staff_request_key', $data['staff_request_key'])->exists()) {
                return;
            }
            $at = CarbonImmutable::parse($data['reserved_at']);
            abort_if($at->lt(now()->startOfMinute()), 422, 'Giờ đặt bàn đã qua.');
            $this->ensureSeats($at, (int) $data['guests'], self::HOLDING_FOR_REQUESTS);
            $data['reserved_at'] = $at;
            $id = DB::table('reservations')->insertGetId($data + [
                'code' => Website::code('DB', 'reservations'), 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit('reservation.staff_created', 'reservation', $id);
        }, 3);

        return back()->with('success', 'Đã tạo lịch đặt bàn tại quầy.');
    }

    public function seat(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner', 'manager', 'cashier']);
        $data = $request->validate(['cafe_table_id' => 'required|integer|exists:cafe_tables,id', 'action' => 'required|in:assign,arrive']);
        DB::transaction(function () use ($id, $data) {
            $table = DB::table('cafe_tables')->where('id', $data['cafe_table_id'])->lockForUpdate()->first();
            abort_unless($table && $table->active && ! $table->deleted_at, 409, 'Bàn không phục vụ.');
            $booking = DB::table('reservations')->where('id', $id)->lockForUpdate()->first();
            abort_unless($booking, 404);
            if ($booking->status === 'arrived' && $booking->cafe_table_id === $table->id) {
                return;
            }
            abort_unless(in_array($booking->status, ['pending', 'confirmed'], true), 409);
            abort_if($table->capacity === null || $table->capacity < $booking->guests, 409, 'Sức chứa bàn không đủ số khách.');
            abort_if($booking->area_id && $table->area_id !== $booking->area_id, 409, 'Bàn khác khu vực đã đặt.');
            $at = CarbonImmutable::parse($booking->reserved_at);
            $duration = self::durationMinutes();
            abort_if(DB::table('reservations')->where('cafe_table_id', $table->id)->where('id', '!=', $id)
                ->whereIn('status', ['confirmed', 'arrived'])->where('reserved_at', '>', $at->subMinutes($duration))
                ->where('reserved_at', '<', $at->addMinutes($duration))->exists(), 409, 'Bàn đã có lịch trùng giờ.');
            $this->ensureSeats($at, (int) $booking->guests, self::HOLDING_FOR_CONFIRMATION, $id);
            $sessionId = null;
            if ($data['action'] === 'arrive') {
                abort_unless($at->isSameDay(now()), 409, 'Chỉ nhận khách trong ngày đặt bàn.');
                abort_if(TableGroup::openSessionFor($table->id, true), 409, 'Bàn đang có khách.');
                $sessionId = DB::table('table_sessions')->insertGetId(['cafe_table_id' => $table->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
                DB::table('orders')->insert(['table_session_id' => $sessionId, 'channel' => 'dine_in', 'source' => 'pos', 'is_demo' => $table->is_demo, 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('reservations')->where('id', $id)->update([
                'cafe_table_id' => $table->id, 'table_session_id' => $sessionId,
                'status' => $data['action'] === 'arrive' ? 'arrived' : 'confirmed',
                'handled_by' => auth()->id(), 'handled_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit('reservation.'.$data['action'], 'reservation', $id, ['table_id' => $table->id, 'session_id' => $sessionId]);
        }, 3);

        return back()->with('success', $data['action'] === 'arrive' ? 'Đã nhận khách và mở phiên phục vụ.' : 'Đã phân bàn và xác nhận lịch.');
    }

    public function waiting(Request $request, ?int $id = null): RedirectResponse
    {
        $this->role(['owner', 'manager', 'cashier']);
        if ($id) {
            $data = $request->validate(['status' => 'required|in:called,seated,cancelled']);
            $current = DB::table('waiting_guests')->where('id', $id)->first();
            abort_unless($current && in_array($current->status, ['waiting', 'called'], true), 409);
            DB::table('waiting_guests')->where('id', $id)->update($data + ['updated_at' => now()]);
            $this->audit('waiting.'.$data['status'], 'waiting_guest', $id);
        } else {
            $data = $request->validate(['name' => 'required|string|max:80', 'phone' => 'nullable|string|max:25', 'guests' => 'required|integer|min:1|max:100']);
            DB::table('waiting_guests')->insert($data + ['created_at' => now(), 'updated_at' => now()]);
        }

        return back()->with('success', 'Đã cập nhật danh sách khách chờ.');
    }

    /**
     * Booking statuses and their labels.
     *
     * @var array<string, string>
     */
    public const STATUSES = [
        'pending' => 'Chờ quán xác nhận',
        'confirmed' => 'Đã xác nhận',
        'rejected' => 'Quán không nhận',
        'cancelled' => 'Đã hủy',
        'arrived' => 'Khách đã đến',
        'no_show' => 'Khách không đến',
    ];

    /**
     * A booking made or changed on the website starts at least this many minutes from now.
     */
    public const LEAD_MINUTES = 30;

    /**
     * The last booking of the day starts this many minutes before closing.
     */
    public const LAST_START_BEFORE_CLOSE = 30;

    /**
     * Minutes between two times offered in the booking form.
     */
    public const STEP_MINUTES = 30;

    /**
     * Bookings whose guests hold seats when a guest asks for a time: requests still waiting count too,
     * so the shop never receives more requests than it has seats.
     *
     * @var list<string>
     */
    private const HOLDING_FOR_REQUESTS = ['pending', 'confirmed', 'arrived'];

    /**
     * Bookings whose guests hold seats when the counter confirms one.
     *
     * @var list<string>
     */
    private const HOLDING_FOR_CONFIRMATION = ['confirmed', 'arrived'];

    public function create(Request $request): View|RedirectResponse
    {
        // The "Đã có mã đặt bàn?" box sends ?ma=: open that booking, or say the code is unknown.
        $lookup = $request->query('ma');
        $lookup = is_string($lookup) ? self::normalizeCode($lookup) : '';
        if ($lookup !== '' && DB::table('reservations')->where('code', $lookup)->exists()) {
            return redirect()->route('site.booking.show', $lookup);
        }
        $view = view('site.booking', [
            'areas' => $this->areas(),
            'customer' => Auth::guard('customer')->user(),
            'window' => self::window(),
            'lookup' => $lookup,
        ]);

        return $lookup === '' ? $view : $view->withErrors([
            'ma' => 'Không tìm thấy lịch đặt bàn có mã '.$lookup.'. Hãy kiểm tra lại mã trên trang xác nhận.',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(ShopSettings::get('booking_enabled') === '1', 409, 'Quán đang tạm ngưng nhận đặt bàn trực tuyến. Vui lòng gọi cho quán.');
        $data = $this->validated($request);
        // A second tap on "Gửi" or a resent form opens the booking already made instead of holding seats twice.
        $key = (string) ($data['request_key'] ?? '');
        $sent = (array) $request->session()->get('booking_requests', []);
        if ($key !== '' && isset($sent[$key])) {
            return redirect()->route('site.booking.show', $sent[$key])->with('guest_notice', 'Yêu cầu này đã được gửi trước đó. Mã đặt bàn của bạn là '.$sent[$key].'.');
        }
        $reservedAt = $this->checkedTime($data['date'], $data['time']);
        $code = DB::transaction(function () use ($data, $reservedAt) {
            $this->ensureSeats($reservedAt, (int) $data['guests'], self::HOLDING_FOR_REQUESTS);
            $code = Website::code('DB', 'reservations');
            $id = DB::table('reservations')->insertGetId([
                'code' => $code, 'customer_id' => Auth::guard('customer')->id(), 'name' => $data['name'], 'phone' => $data['phone'],
                'email' => $data['email'] ?? null, 'reserved_at' => $reservedAt, 'guests' => $data['guests'],
                'area_id' => $data['area_id'] ?? null, 'note' => $data['note'] ?? null, 'status' => 'pending',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit('reservation.requested', 'reservation', $id, ['code' => $code]);

            return $code;
        }, 3);
        if ($key !== '') {
            $request->session()->put('booking_requests', array_slice([$key => $code] + $sent, 0, 5, true));
        }

        return redirect()->route('site.booking.show', $code)->with('guest_notice', 'Đã gửi yêu cầu đặt bàn. Hãy lưu mã '.$code.' để tra cứu.');
    }

    public function show(string $code): View
    {
        $reservation = $this->find($code);

        return view('site.booking-show', [
            'reservation' => $reservation,
            'areas' => $this->areas(),
            'statusLabel' => self::STATUSES[$reservation->status] ?? $reservation->status,
            'window' => self::window(),
            'canChange' => $this->canChange($reservation),
            'canCancel' => $this->canCancel($reservation),
            'bookingOpen' => ShopSettings::get('booking_enabled') === '1',
        ]);
    }

    /**
     * Change the booking (SRS A07.10). A new day, time, party size or area needs the shop to confirm again;
     * a new name, phone, email or note keeps the current status.
     */
    public function update(Request $request, string $code): RedirectResponse
    {
        $code = self::normalizeCode($code);
        // A party booked before the owner lowered the capacity may still fix its name or note.
        $data = $this->validated($request, (int) DB::table('reservations')->where('code', $code)->value('guests'));
        $result = DB::transaction(function () use ($code, $data) {
            $reservation = DB::table('reservations')->where('code', $code)->lockForUpdate()->first();
            abort_unless($reservation, 404);
            abort_unless(in_array($reservation->status, ['pending', 'confirmed'], true), 409, 'Lịch này không còn sửa được.');
            abort_unless($this->canChange($reservation), 409, 'Lịch sắp tới giờ hẹn nên không đổi trên website được nữa. Vui lòng gọi cho quán.');
            $before = CarbonImmutable::parse($reservation->reserved_at);
            $timeChanged = $before->format('Y-m-d H:i') !== $data['date'].' '.$data['time'];
            $seatingChanged = $timeChanged || (int) $data['guests'] !== (int) $reservation->guests
                || (string) ($data['area_id'] ?? '') !== (string) ($reservation->area_id ?? '');
            if ($seatingChanged) {
                abort_unless(ShopSettings::get('booking_enabled') === '1', 409, 'Quán đang tạm ngưng nhận đặt bàn trực tuyến nên chưa đổi được giờ, số khách hay khu vực. Vui lòng gọi cho quán.');
            }
            $reservedAt = $timeChanged ? $this->checkedTime($data['date'], $data['time']) : $before;
            if ($timeChanged || (int) $data['guests'] > (int) $reservation->guests) {
                $this->ensureSeats($reservedAt, (int) $data['guests'], self::HOLDING_FOR_REQUESTS, (int) $reservation->id);
            }
            DB::table('reservations')->where('id', $reservation->id)->update([
                'name' => $data['name'], 'phone' => $data['phone'], 'email' => $data['email'] ?? null, 'reserved_at' => $reservedAt,
                'guests' => $data['guests'], 'area_id' => $data['area_id'] ?? null, 'note' => $data['note'] ?? null,
                'status' => $seatingChanged ? 'pending' : $reservation->status, 'updated_at' => now(),
                'cafe_table_id' => $seatingChanged ? null : $reservation->cafe_table_id,
            ]);
            $this->audit($seatingChanged ? 'reservation.changed' : 'reservation.details_changed', 'reservation', (int) $reservation->id, [
                'code' => $code, 'status_before' => $reservation->status,
                'from' => $before->format('Y-m-d H:i'), 'to' => $reservedAt->format('Y-m-d H:i'),
                'guests_from' => (int) $reservation->guests, 'guests_to' => (int) $data['guests'],
            ]);

            return $seatingChanged ? $reservation->status : 'kept';
        }, 3);

        return redirect()->route('site.booking.show', $code)->with('guest_notice', match ($result) {
            'confirmed' => 'Đã đổi lịch. Lịch quay về “Chờ quán xác nhận” cho tới khi quán xác nhận lại thông tin mới.',
            'pending' => 'Đã đổi thông tin. Quán sẽ xác nhận lịch mới của bạn.',
            default => 'Đã lưu thay đổi. Trạng thái lịch giữ nguyên.',
        });
    }

    /**
     * Cancel the booking before its time (SRS A07.11). No deposit is taken, so nothing has to be refunded.
     */
    public function cancel(string $code): RedirectResponse
    {
        $code = self::normalizeCode($code);
        DB::transaction(function () use ($code) {
            $reservation = DB::table('reservations')->where('code', $code)->lockForUpdate()->first();
            abort_unless($reservation, 404);
            abort_unless(in_array($reservation->status, ['pending', 'confirmed'], true), 409, 'Lịch này không còn hủy được.');
            abort_unless($this->canCancel($reservation), 409, 'Đã qua giờ hẹn nên không hủy trên website được. Vui lòng gọi cho quán.');
            DB::table('reservations')->where('id', $reservation->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
            $this->audit('reservation.cancelled', 'reservation', (int) $reservation->id, ['by' => 'guest', 'code' => $code]);
        }, 3);

        return redirect()->route('site.booking.show', $code)->with('guest_notice', 'Đã hủy đặt bàn.');
    }

    public function index(Request $request): View
    {
        $this->role(['owner', 'manager', 'cashier']);
        $request->validate(['ngay' => 'nullable|date_format:Y-m-d'], ['ngay.date_format' => 'Ngày cần xem chưa đúng định dạng năm-tháng-ngày.']);
        $day = CarbonImmutable::parse((string) $request->query('ngay', now()->toDateString()))->startOfDay();
        $reservations = DB::table('reservations as r')->leftJoin('areas as a', 'a.id', '=', 'r.area_id')
            ->whereBetween('r.reserved_at', [$day, $day->endOfDay()])
            ->orderBy('r.reserved_at')->select('r.*', 'a.name as area_name')->get();
        $pending = DB::table('reservations as r')->leftJoin('areas as a', 'a.id', '=', 'r.area_id')
            ->where('r.status', 'pending')->where('r.reserved_at', '>=', now()->startOfDay())
            ->orderBy('r.reserved_at')->select('r.*', 'a.name as area_name')->get();

        return view('staff.reservations', [
            'tables' => DB::table('cafe_tables')->where('active', true)->whereNull('deleted_at')->orderBy('name')->get(),
            'waitingGuests' => DB::table('waiting_guests')->whereIn('status', ['waiting', 'called'])->orderBy('id')->get(),
            'day' => $day, 'reservations' => $reservations, 'pending' => $pending, 'statuses' => self::STATUSES,
            'capacity' => ShopSettings::int('booking_capacity'),
            'seatsTaken' => $this->seatsTaken($pending->concat($reservations->where('status', 'pending'))->unique('id')),
        ]);
    }

    /**
     * Counter decision on a booking: confirm (only while confirmed seats allow it), reject, or record arrival.
     */
    public function decide(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner', 'manager', 'cashier']);
        if ($request->input('status') === 'arrived') {
            $booking = DB::table('reservations')->find($id);
            abort_unless($booking, 404);
            abort_unless($booking->cafe_table_id, 422, 'Hãy chọn bàn và dùng Nhận khách & mở bàn.');
            $request->merge(['cafe_table_id' => $booking->cafe_table_id, 'action' => 'arrive']);

            return $this->seat($request, $id);
        }
        $data = $request->validate([
            'status' => 'required|in:confirmed,rejected,arrived,no_show',
            'staff_note' => 'nullable|required_if:status,rejected|string|max:255',
        ], [
            'status.required' => 'Hãy chọn thao tác cho lịch đặt bàn.',
            'status.in' => 'Thao tác với lịch đặt bàn không hợp lệ.',
            'staff_note.required_if' => 'Hãy ghi lý do không nhận để báo cho khách.',
            'staff_note.string' => 'Lời nhắn cho khách chưa hợp lệ.',
            'staff_note.max' => 'Lời nhắn cho khách tối đa :max ký tự.',
        ]);
        DB::transaction(function () use ($id, $data) {
            $reservation = DB::table('reservations')->where('id', $id)->lockForUpdate()->first();
            abort_unless($reservation, 404);
            $allowed = [
                'confirmed' => ['pending'],
                'rejected' => ['pending', 'confirmed'],
                'arrived' => ['confirmed', 'pending'],
                'no_show' => ['confirmed'],
            ];
            abort_unless(in_array($reservation->status, $allowed[$data['status']], true), 409, 'Trạng thái đặt bàn đã thay đổi. Hãy tải lại trang.');
            $reservedAt = CarbonImmutable::parse($reservation->reserved_at);
            abort_if($data['status'] === 'arrived' && ! $reservedAt->isSameDay(now()), 409, 'Chỉ ghi nhận khách đã đến trong ngày đặt bàn.');
            abort_if($data['status'] === 'no_show' && $reservedAt->isFuture(), 409, 'Chưa tới giờ hẹn nên chưa ghi nhận khách không đến.');
            if ($data['status'] === 'confirmed') {
                $this->ensureSeats($reservedAt, (int) $reservation->guests, self::HOLDING_FOR_CONFIRMATION, (int) $reservation->id);
            }
            DB::table('reservations')->where('id', $id)->update([
                'status' => $data['status'], 'staff_note' => $data['staff_note'] ?? $reservation->staff_note,
                'handled_by' => Auth::id(), 'handled_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit('reservation.'.$data['status'], 'reservation', $id, ['code' => $reservation->code]);
        }, 3);

        return back()->with('success', 'Đã cập nhật đặt bàn.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, int $currentGuests = 0): array
    {
        return $request->validate([
            'name' => 'required|string|max:80',
            'phone' => ['required', 'string', 'max:20', 'regex:/^\+?[0-9 .]{8,15}$/'],
            'email' => 'nullable|email|max:160',
            'date' => 'required|date_format:Y-m-d',
            'time' => 'required|date_format:H:i',
            'guests' => 'required|integer|min:1|max:'.max(1, ShopSettings::int('booking_capacity'), $currentGuests),
            'area_id' => 'nullable|integer|exists:areas,id',
            'note' => 'nullable|string|max:300',
            'request_key' => 'nullable|string|max:64',
            'website' => 'prohibited',
        ], [
            'name.required' => 'Vui lòng nhập họ và tên.',
            'name.string' => 'Họ và tên chưa hợp lệ.',
            'name.max' => 'Họ và tên tối đa :max ký tự.',
            'phone.required' => 'Vui lòng nhập số điện thoại để quán xác nhận.',
            'phone.string' => 'Số điện thoại chưa đúng.',
            'phone.max' => 'Số điện thoại chưa đúng.',
            'phone.regex' => 'Số điện thoại chưa đúng.',
            'email.email' => 'Email chưa đúng định dạng.',
            'email.max' => 'Email tối đa :max ký tự.',
            'date.required' => 'Vui lòng chọn ngày đến.',
            'date.date_format' => 'Ngày đến chưa đúng.',
            'time.required' => 'Vui lòng chọn giờ đến.',
            'time.date_format' => 'Giờ đến chưa đúng.',
            'guests.required' => 'Vui lòng chọn số khách.',
            'guests.integer' => 'Số khách chưa đúng.',
            'guests.min' => 'Cần ít nhất :min khách.',
            'guests.max' => 'Nhóm đông hơn :max khách vui lòng gọi điện cho quán.',
            'area_id.integer' => 'Khu vực đã chọn không còn. Hãy chọn lại.',
            'area_id.exists' => 'Khu vực đã chọn không còn. Hãy chọn lại.',
            'note.string' => 'Ghi chú chưa hợp lệ.',
            'note.max' => 'Ghi chú tối đa :max ký tự.',
            'request_key.string' => 'Không gửi được yêu cầu. Hãy tải lại trang rồi thử lại.',
            'request_key.max' => 'Không gửi được yêu cầu. Hãy tải lại trang rồi thử lại.',
            'website.prohibited' => 'Không gửi được yêu cầu. Hãy tải lại trang rồi thử lại.',
        ]);
    }

    /**
     * The booking time, refused when it is too soon, too far ahead or outside opening hours (SRS A07.01–A07.02).
     * Times are the shop's local time (config app.timezone), like now().
     */
    private function checkedTime(string $date, string $time): CarbonImmutable
    {
        $reservedAt = CarbonImmutable::createFromFormat('!Y-m-d H:i', $date.' '.$time);
        abort_if($reservedAt->lessThan(now()->addMinutes(self::LEAD_MINUTES)), 422, 'Hãy chọn giờ cách hiện tại ít nhất '.self::LEAD_MINUTES.' phút.');
        $daysAhead = max(0, ShopSettings::int('booking_days_ahead'));
        if ($reservedAt->greaterThan(now()->startOfDay()->addDays($daysAhead)->endOfDay())) {
            abort(422, $daysAhead > 0 ? 'Quán chỉ nhận đặt trước tối đa '.$daysAhead.' ngày.' : 'Quán chỉ nhận đặt bàn trong ngày.');
        }
        abort_if(Website::isClosedOn($reservedAt), 422, 'Quán nghỉ ngày '.$reservedAt->format('d/m/Y').'. Vui lòng chọn ngày khác.');
        $hours = Website::hoursOn($reservedAt->startOfDay());
        abort_if($hours === null, 422, 'Quán chưa cài giờ mở cửa nên chưa nhận đặt bàn trực tuyến. Vui lòng gọi cho quán.');
        $lastStart = $hours[1]->subMinutes(self::LAST_START_BEFORE_CLOSE);
        if ($reservedAt->lessThan($hours[0]) || $reservedAt->greaterThan($lastStart)) {
            abort(422, 'Giờ đặt nằm ngoài giờ nhận khách. Quán nhận đặt bàn từ '.$hours[0]->format('H:i').' đến '.$lastStart->format('H:i').'.');
        }

        return $reservedAt;
    }

    /**
     * Days and times the booking form offers now (SRS A07.01–A07.02), matching checkedTime(): every STEP_MINUTES
     * from opening until LAST_START_BEFORE_CLOSE minutes before closing, from LEAD_MINUTES ahead until
     * booking_days_ahead days ahead.
     *
     * @return array{today: string, first_date: string, last_date: string, days_ahead: int, open: string, close: string, last_start: string|null, times: list<string>, earliest_today: string, lead: int, closed_dates: list<string>, bookable: bool}
     */
    private static function window(): array
    {
        $now = CarbonImmutable::now();
        $daysAhead = max(0, ShopSettings::int('booking_days_ahead'));
        // The usual hours give the times of every day; holidays are skipped below and refused in checkedTime().
        $hours = Website::regularHours($now->startOfDay());
        $times = [];
        $lastStart = null;
        if ($hours !== null) {
            $lastStart = $hours[1]->subMinutes(self::LAST_START_BEFORE_CLOSE);
            for ($slot = $hours[0]; $slot->lessThanOrEqualTo($lastStart); $slot = $slot->addMinutes(self::STEP_MINUTES)) {
                $times[] = $slot->format('H:i');
            }
        }
        // Earliest start today, rounded up to the next whole minute; after midnight nothing is left today.
        $earliest = $now->addMinutes(self::LEAD_MINUTES);
        if ($earliest->format('s.u') !== '00.000000') {
            $earliest = $earliest->startOfMinute()->addMinute();
        }
        $earliestToday = $earliest->isSameDay($now) ? $earliest->format('H:i') : '24:00';
        $todayHasTime = ! Website::isClosedOn($now) && collect($times)->contains(fn (string $time): bool => $time >= $earliestToday);
        $first = $todayHasTime ? $now : $now->addDay();
        $lastDate = $now->addDays($daysAhead)->toDateString();
        while (Website::isClosedOn($first) && $first->toDateString() <= $lastDate) {
            $first = $first->addDay();
        }
        $firstDate = $first->toDateString();
        $closedDates = collect(Website::closedDates())
            ->filter(fn (string $date): bool => $date >= $now->toDateString() && $date <= $lastDate)
            ->map(fn (string $date): string => CarbonImmutable::createFromFormat('!Y-m-d', $date)->format('d/m'))
            ->values()->all();

        return [
            'today' => $now->toDateString(),
            'first_date' => $firstDate,
            'last_date' => $lastDate,
            'days_ahead' => $daysAhead,
            'open' => ShopSettings::get('open_time'),
            'close' => ShopSettings::get('close_time'),
            'last_start' => $lastStart?->format('H:i'),
            'times' => $times,
            'earliest_today' => $earliestToday,
            'lead' => self::LEAD_MINUTES,
            'closed_dates' => $closedDates,
            'bookable' => $times !== [] && $firstDate <= $lastDate,
        ];
    }

    /**
     * Stop when the party does not fit in the seats left around that time (SRS A07.05). Call inside a transaction:
     * the bookings of the window are read with a write lock, so two requests for the same seats run one after the other.
     *
     * @param  list<string>  $statuses
     */
    private function ensureSeats(CarbonImmutable $reservedAt, int $guests, array $statuses, ?int $exceptId = null): void
    {
        $duration = self::durationMinutes();
        $taken = (int) DB::table('reservations')->whereIn('status', $statuses)
            ->when($exceptId, fn ($query) => $query->where('id', '!=', $exceptId))
            ->where('reserved_at', '>', $reservedAt->subMinutes($duration))
            ->where('reserved_at', '<', $reservedAt->addMinutes($duration))
            ->lockForUpdate()->sum('guests');
        $left = ShopSettings::int('booking_capacity') - $taken;
        abort_if($guests > $left, 409, $left > 0
            ? 'Khung giờ này chỉ còn chỗ cho '.$left.' khách. Hãy chọn giờ khác hoặc gọi cho quán.'
            : 'Khung giờ này đã hết chỗ đặt trước. Hãy chọn giờ khác.');
    }

    /**
     * Guests already confirmed or seated around each waiting booking, so the counter sees before confirming
     * whether it still fits (SRS A07.05). Same window as ensureSeats().
     *
     * @param  Collection<int, object>  $bookings
     * @return array<int, int>
     */
    private function seatsTaken(Collection $bookings): array
    {
        if ($bookings->isEmpty()) {
            return [];
        }
        $duration = self::durationMinutes();
        $held = DB::table('reservations')->whereIn('status', self::HOLDING_FOR_CONFIRMATION)
            ->where('reserved_at', '>', CarbonImmutable::parse($bookings->min('reserved_at'))->subMinutes($duration))
            ->where('reserved_at', '<', CarbonImmutable::parse($bookings->max('reserved_at'))->addMinutes($duration))
            ->get(['reserved_at', 'guests'])
            ->map(fn (object $other): array => [CarbonImmutable::parse($other->reserved_at)->getTimestamp(), (int) $other->guests]);
        $taken = [];
        foreach ($bookings as $booking) {
            $at = CarbonImmutable::parse($booking->reserved_at)->getTimestamp();
            $taken[(int) $booking->id] = (int) $held->filter(fn (array $other): bool => abs($other[0] - $at) < $duration * 60)
                ->sum(fn (array $other): int => $other[1]);
        }

        return $taken;
    }

    private static function durationMinutes(): int
    {
        return max(15, ShopSettings::int('booking_duration_minutes'));
    }

    /**
     * Whether the guest may still change the booking on the website: it is open and starts at least LEAD_MINUTES from now.
     */
    private function canChange(object $reservation): bool
    {
        return in_array($reservation->status, ['pending', 'confirmed'], true)
            && CarbonImmutable::parse($reservation->reserved_at)->greaterThanOrEqualTo(now()->addMinutes(self::LEAD_MINUTES));
    }

    /**
     * Whether the guest may still cancel the booking on the website: it is open and its time has not come.
     */
    private function canCancel(object $reservation): bool
    {
        return in_array($reservation->status, ['pending', 'confirmed'], true)
            && CarbonImmutable::parse($reservation->reserved_at)->isFuture();
    }

    /**
     * Booking code as typed by a guest: upper case, spaces removed, "DB-" added to a bare 6-character code.
     */
    private static function normalizeCode(string $code): string
    {
        $code = strtoupper((string) preg_replace('/\s+/', '', $code));
        if (preg_match('/^(?:DB-?)?([A-Z0-9]{6})$/', $code, $match) === 1) {
            return 'DB-'.$match[1];
        }

        return substr($code, 0, 20);
    }

    /**
     * Areas a guest may ask for. The shop still picks the table when it confirms.
     *
     * @return Collection<int, object>
     */
    private function areas(): Collection
    {
        return DB::table('areas')->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'description']);
    }

    private function find(string $code): object
    {
        $reservation = DB::table('reservations as r')->leftJoin('areas as a', 'a.id', '=', 'r.area_id')
            ->where('r.code', self::normalizeCode($code))->select('r.*', 'a.name as area_name')->first();
        abort_unless($reservation, 404);

        return $reservation;
    }
}
