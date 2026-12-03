{{-- Inline stroke icon. Usage: @include('guest.partials.icon', ['name' => 'bell']) --}}
<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
@switch($name)
    @case('bell')<path d="M6 8a6 6 0 1 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/>@break
    @case('receipt')<path d="M4 2v20l2-1 2 1 2-1 2 1 2-1 2 1 2-1 2 1V2l-2 1-2-1-2 1-2-1-2 1-2-1-2 1Z"/><path d="M16 8h-6a2 2 0 1 0 0 4h4a2 2 0 1 1 0 4H8"/><path d="M12 17.5v-11"/>@break
    @case('search')<circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>@break
    @case('plus')<path d="M12 5v14M5 12h14"/>@break
    @case('cart')<circle cx="8" cy="21" r="1"/><circle cx="19" cy="21" r="1"/><path d="M2.05 2.05h2l2.66 12.42a2 2 0 0 0 2 1.58h9.78a2 2 0 0 0 1.95-1.57l1.65-7.43H5.12"/>@break
    @case('x')<path d="M18 6 6 18M6 6l12 12"/>@break
    @case('back')<path d="m15 18-6-6 6-6"/>@break
    @case('check')<path d="M20 6 9 17l-5-5"/>@break
    @case('clock')<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>@break
    @case('alert')<circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/>@break
    @case('send')<path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/>@break
@endswitch
</svg>
