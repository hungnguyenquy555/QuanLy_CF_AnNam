<div class="dash-alert is-{{ $alert['level'] }}">
    <i class="bi {{ $alert['level'] === 'danger' ? 'bi-exclamation-octagon-fill' : 'bi-exclamation-triangle-fill' }}" title="{{ $alert['level'] === 'danger' ? 'Nghiêm trọng' : 'Cần xem' }}"></i>
    <div>@if($alert['url'])<a href="{{ $alert['url'] }}">{{ $alert['title'] }}</a>@else{{ $alert['title'] }}@endif<small>{{ $alert['detail'] }}</small></div>
</div>
