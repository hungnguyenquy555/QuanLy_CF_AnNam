{{-- Booking form fields, shared by the new-booking form and the change form.
     Needs $areas, $values (name, phone, email, date, time, guests, area_id, note) and $window (days and times
     ReservationController offers now). $idPrefix keeps the ids unique. --}}
@php
    $idPrefix = $idPrefix ?? 'booking';
    $capacity = max(1, (int) $shop['booking_capacity']);
    $timeOptions = $window['times'];
    $selectedDate = (string) ($values['date'] ?? '');
    $selectedTime = (string) ($values['time'] ?? '');
    if ($selectedTime !== '' && $timeOptions && ! in_array($selectedTime, $timeOptions, true)) {
        $timeOptions[] = $selectedTime;
        sort($timeOptions);
    }
    // A booking made when the shop took bookings further ahead keeps its own day.
    $maxDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate) === 1 ? max($window['last_date'], $selectedDate) : $window['last_date'];
    $tooSoon = fn (string $time): bool => $selectedDate === $window['today'] && $time < $window['earliest_today'];
    $selectedGuests = (int) ($values['guests'] ?? min(2, $capacity));
    $maxGuests = max($capacity, $selectedGuests);
    $selectedArea = (string) ($values['area_id'] ?? '');
    $errorStyle = 'display:block;color:var(--s-red);font-weight:600';
@endphp
<div class="row2">
    <div class="s-field">
        <label for="{{ $idPrefix }}-name">Họ và tên</label>
        <input id="{{ $idPrefix }}-name" name="name" maxlength="80" autocomplete="name" value="{{ $values['name'] ?? '' }}" required @error('name') aria-invalid="true" @enderror>
        @error('name')<small class="s-field-error" style="{{ $errorStyle }}">{{ $message }}</small>@enderror
    </div>
    <div class="s-field">
        <label for="{{ $idPrefix }}-phone">Số điện thoại</label>
        <input id="{{ $idPrefix }}-phone" name="phone" type="tel" inputmode="tel" maxlength="20" autocomplete="tel" value="{{ $values['phone'] ?? '' }}" required @error('phone') aria-invalid="true" @enderror>
        @error('phone')<small class="s-field-error" style="{{ $errorStyle }}">{{ $message }}</small>@enderror
        <small>Quán gọi hoặc nhắn số này để xác nhận.</small>
    </div>
</div>
<div class="s-field">
    <label for="{{ $idPrefix }}-email">Email <small>(không bắt buộc)</small></label>
    <input id="{{ $idPrefix }}-email" name="email" type="email" maxlength="160" autocomplete="email" value="{{ $values['email'] ?? '' }}" @error('email') aria-invalid="true" @enderror>
    @error('email')<small class="s-field-error" style="{{ $errorStyle }}">{{ $message }}</small>@enderror
</div>
<div class="row2">
    <div class="s-field">
        <label for="{{ $idPrefix }}-date">Ngày</label>
        <input id="{{ $idPrefix }}-date" name="date" type="date" min="{{ $window['first_date'] }}" max="{{ $maxDate }}" value="{{ $selectedDate }}" required data-booking-date @error('date') aria-invalid="true" @enderror>
        @error('date')<small class="s-field-error" style="{{ $errorStyle }}">{{ $message }}</small>@enderror
        <small>@if($window['days_ahead'] > 0)Nhận đặt trước tối đa {{ $window['days_ahead'] }} ngày.@else Chỉ nhận đặt bàn trong ngày.@endif @if(! empty($window['closed_dates']))Quán nghỉ ngày {{ implode(', ', $window['closed_dates']) }}.@endif</small>
    </div>
    <div class="s-field">
        <label for="{{ $idPrefix }}-time">Giờ đến</label>
        @if($timeOptions)
            <select id="{{ $idPrefix }}-time" name="time" required data-booking-time data-today="{{ $window['today'] }}" data-earliest="{{ $window['earliest_today'] }}" @error('time') aria-invalid="true" @enderror>
                <option value="">Chọn giờ</option>
                @foreach($timeOptions as $time)
                    <option value="{{ $time }}" @selected($time === $selectedTime) @disabled($tooSoon($time))>{{ $time }}</option>
                @endforeach
            </select>
        @else
            <input id="{{ $idPrefix }}-time" name="time" type="time" step="1800" value="{{ $selectedTime }}" required @error('time') aria-invalid="true" @enderror>
        @endif
        @error('time')<small class="s-field-error" style="{{ $errorStyle }}">{{ $message }}</small>@enderror
        <small>Quán mở {{ $window['open'] }} – {{ $window['close'] }}@if($window['last_start']), nhận đặt bàn đến {{ $window['last_start'] }}@endif. Đặt trước ít nhất {{ $window['lead'] }} phút.</small>
    </div>
    <div class="s-field">
        <label for="{{ $idPrefix }}-guests">Số khách</label>
        <select id="{{ $idPrefix }}-guests" name="guests" required @error('guests') aria-invalid="true" @enderror>
            @for($count = 1; $count <= $maxGuests; $count++)
                <option value="{{ $count }}" @selected($count === $selectedGuests)>{{ $count }} khách</option>
            @endfor
        </select>
        @error('guests')<small class="s-field-error" style="{{ $errorStyle }}">{{ $message }}</small>@enderror
        <small>Nhóm trên {{ $capacity }} khách vui lòng gọi quán.</small>
    </div>
</div>
<div class="s-field">
    <label for="{{ $idPrefix }}-area">Khu vực mong muốn</label>
    <select id="{{ $idPrefix }}-area" name="area_id" @error('area_id') aria-invalid="true" @enderror>
        <option value="">Không chọn khu vực</option>
        @foreach($areas as $area)
            <option value="{{ $area->id }}" @selected($selectedArea === (string) $area->id)>{{ $area->name }}@if(! empty($area->description)) · {{ $area->description }}@endif</option>
        @endforeach
    </select>
    @error('area_id')<small class="s-field-error" style="{{ $errorStyle }}">{{ $message }}</small>@enderror
    <small>Quán xếp theo khu vực bạn chọn khi còn chỗ, nhưng không giữ trước một bàn cụ thể.</small>
</div>
<div class="s-field">
    <label for="{{ $idPrefix }}-note">Ghi chú cho quán <small>(không bắt buộc)</small></label>
    <textarea id="{{ $idPrefix }}-note" name="note" rows="3" maxlength="300" placeholder="Ví dụ: có trẻ nhỏ, cần ổ cắm, tổ chức sinh nhật" @error('note') aria-invalid="true" @enderror>{{ $values['note'] ?? '' }}</textarea>
    @error('note')<small class="s-field-error" style="{{ $errorStyle }}">{{ $message }}</small>@enderror
</div>
<div class="s-hp" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
@once
@push('scripts')
<script>
(function () {
    // Times too soon for today cannot be picked; other days offer every time. The server checks again.
    document.querySelectorAll('[data-booking-time]').forEach(function (select) {
        var date = select.form ? select.form.querySelector('[data-booking-date]') : null;
        if (!date) { return; }
        var sync = function () {
            var today = date.value === select.getAttribute('data-today');
            var earliest = select.getAttribute('data-earliest');
            Array.prototype.forEach.call(select.options, function (option) {
                if (option.value) { option.disabled = today && option.value < earliest; }
            });
            if (select.selectedIndex > 0 && select.options[select.selectedIndex].disabled) { select.value = ''; }
        };
        date.addEventListener('change', sync);
        sync();
    });
})();
</script>
@endpush
@endonce
