<ul class="nav page-tabs mb-3">
    <li class="nav-item">
        <a class="nav-link {{ request()->routeIs('c03.index') ? 'active' : '' }}" href="{{ route('c03.index') }}">
            <i class="bi bi-journal-text me-1"></i>Công thức & định lượng
        </a>
    </li>
</ul>
@if($errors->any())
    <div class="alert alert-danger">
        @foreach($errors->all() as $error)
            <div>{{ $error }}</div>
        @endforeach
    </div>
@endif
