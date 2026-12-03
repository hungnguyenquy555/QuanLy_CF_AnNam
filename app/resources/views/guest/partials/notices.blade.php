@if(session('guest_notice'))<div class="g-notice" role="status">@include('guest.partials.icon', ['name' => 'check']) <span>{{ session('guest_notice') }}</span></div>@endif
@if(session('success'))<div class="g-notice" role="status">{{ session('success') }}</div>@endif
@if($errors->any())<div class="g-notice error" role="alert"><div><strong>Chưa gửi được:</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div></div>@endif
