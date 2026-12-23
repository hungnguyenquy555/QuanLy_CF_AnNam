@extends('layouts.metis')
@section('title', 'Cài đặt thông báo · '.$shop['shop_name'])
@section('topbar', 'Thông báo')
@section('content')
@php
    $dayFields = [
        'stock_expiry_days' => ['Nguyên liệu sắp hết hạn', 365],
        'debt_due_warning_days' => ['Công nợ sắp đến hạn', 90],
        'asset_maintenance_warning_days' => ['Thiết bị sắp đến lịch bảo trì', 90],
    ];
@endphp
<x-page-header title="Cài đặt thông báo" subtitle="Chọn vai trò nào nhận loại thông báo nào, và báo trước bao nhiêu ngày." :back="['url' => route('f03.index'), 'label' => 'Thông báo']" />

<form method="post" action="{{ route('f03.settings.save') }}" class="mb-4">@csrf
    <div class="card mb-3">
        <div class="card-header"><h2 class="h6 mb-0">Ai nhận thông báo gì</h2></div>
        <div class="table-responsive">
            <table class="table align-middle mb-0 notify-matrix">
                <thead>
                    <tr><th class="ps-3" scope="col">Thông báo</th>@foreach($roles as $roleLabel)<th class="text-center" scope="col">{{ $roleLabel }}</th>@endforeach</tr>
                </thead>
                <tbody>
                @foreach($types as $event => $type)
                    <tr>
                        <th class="ps-3 fw-normal" scope="row"><i class="bi {{ $type['icon'] }} text-muted me-2" aria-hidden="true"></i>{{ $type['label'] }}</th>
                        @foreach($roles as $role => $roleLabel)
                            <td class="text-center">
                                @if(in_array($role, $type['roles'], true))
                                    <input class="form-check-input" type="checkbox" name="recipients[{{ $event }}][]" value="{{ $role }}" aria-label="{{ $roleLabel }}: {{ $type['label'] }}" @checked(in_array($role, $recipients[$event], true))>
                                @endif
                            </td>
                        @endforeach
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="card-footer small text-muted">Ô trống là vai trò không mở được trang của việc đó. Lịch làm và đơn nghỉ luôn báo cho đúng người liên quan.</div>
    </div>

    <div class="card mb-3">
        <div class="card-header"><h2 class="h6 mb-0">Báo trước bao nhiêu ngày</h2></div>
        <div class="card-body">
            <div class="row g-3">
                @foreach($dayFields as $name => [$label, $max])
                    <div class="col-md-4">
                        <label class="form-label" for="{{ $name }}">{{ $label }}</label>
                        <div class="input-group">
                            <input class="form-control @error($name) is-invalid @enderror" id="{{ $name }}" type="number" name="{{ $name }}" min="1" max="{{ $max }}" value="{{ old($name, $days[$name]) }}" required>
                            <span class="input-group-text">ngày</span>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    </div>
    <button class="btn btn-primary"><i class="bi bi-check2 me-1"></i>Lưu cài đặt</button>
</form>

@include('system.f03._messages')
@endsection
