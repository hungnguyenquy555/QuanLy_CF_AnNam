@if(\App\Support\TurnstileCaptcha::enabled())
    <div class="my-3">
        <div class="cf-turnstile" data-sitekey="{{ \App\Support\TurnstileCaptcha::siteKey() }}"></div>
    </div>
    @once
        <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
    @endonce
@endif
