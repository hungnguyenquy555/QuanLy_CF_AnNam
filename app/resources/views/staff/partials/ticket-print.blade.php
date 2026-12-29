{{-- Bar ticket button: straight to the network printer when it is on, otherwise the browser's print window. --}}
@if(\App\Domains\Pos\Services\B05_Invoice\LanPrinter::enabled())
    <form method="post" class="{{ $formClass ?? '' }}" action="{{ route('staff.batches.print', $batchId) }}">@csrf <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}"><button class="{{ $class }}" title="In phiếu pha chế" aria-label="In phiếu pha chế"><i class="bi bi-printer"></i>{{ $slotText ?? '' }}</button></form>
@else
    <a class="{{ $class }} {{ $formClass ?? '' }}" href="{{ route('staff.print-ticket', ['id' => $batchId, 'auto' => 1]) }}" target="_blank" title="In phiếu pha chế" aria-label="In phiếu pha chế"><i class="bi bi-printer"></i>{{ $slotText ?? '' }}</a>
@endif
