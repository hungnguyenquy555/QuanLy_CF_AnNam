@extends('layouts.metis')
@section('title', 'Hồ sơ trùng · '.$shop['shop_name'])
@section('topbar', 'Hồ sơ khách trùng (E01)')

@section('content')
<x-page-header
    title="Phát hiện hồ sơ trùng"
    subtitle="Hồ sơ cùng số điện thoại hoặc cùng họ tên và ngày sinh. Chọn hồ sơ chính rồi xem trước trước khi hợp nhất; không hồ sơ nào bị xóa."
/>

@include('crm.e01._nav')

@if(empty($duplicates))
    <div class="card"><div class="card-body text-center text-muted py-5"><strong>Chưa có dữ liệu</strong><div class="small mt-1">Không phát hiện hồ sơ trùng.</div></div></div>
@else
    @foreach($duplicates as $group)
        <div class="card mb-3">
            <div class="card-header"><h2 class="h6 mb-0">{{ $group['reason'] }}</h2></div>
            <div class="card-body">
                <form method="get" action="{{ route('e01.merge.preview') }}" class="row g-2 align-items-end">
                    <div class="col-md-5">
                        <label class="form-label small">Hồ sơ chính (giữ lại)</label>
                        <select class="form-select form-select-sm" name="primary_id" aria-label="Hồ sơ chính">
                            @foreach($group['customers'] as $c)<option value="{{ $c->id }}">{{ $c->code ?? '#'.$c->id }} · {{ $c->name }} · {{ $fullContact ? $c->email : \App\Domains\Crm\Services\E01_Crm\CustomerContact::maskEmail($c->email) }}</option>@endforeach
                        </select>
                    </div>
                    <div class="col-md-5">
                        <label class="form-label small">Hồ sơ phụ (gộp vào hồ sơ chính)</label>
                        <select class="form-select form-select-sm" name="secondary_id" aria-label="Hồ sơ phụ">
                            @foreach(array_reverse($group['customers']) as $c)<option value="{{ $c->id }}">{{ $c->code ?? '#'.$c->id }} · {{ $c->name }} · {{ $fullContact ? $c->email : \App\Domains\Crm\Services\E01_Crm\CustomerContact::maskEmail($c->email) }}</option>@endforeach
                        </select>
                    </div>
                    <div class="col-md-2"><button class="btn btn-sm btn-outline-primary w-100" type="submit">Xem trước</button></div>
                </form>
            </div>
        </div>
    @endforeach
@endif
@endsection
