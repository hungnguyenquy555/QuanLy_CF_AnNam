@extends('layouts.metis')
@section('title', 'Nhóm khách hàng · '.$shop['shop_name'])
@section('topbar', 'Nhóm khách hàng (E01)')

@section('content')
<x-page-header
    title="Nhóm khách hàng"
    subtitle="Nhóm tĩnh (chọn khách), nhóm VIP được duyệt, hoặc nhóm điều kiện động tự cập nhật theo phân loại, hạng, nhãn, đồng ý quảng cáo."
/>

@include('crm.e01._nav')

@if($canEdit)
<div class="card mb-4">
    <div class="card-header"><h2 class="h6 mb-0">Tạo nhóm</h2></div>
    <div class="card-body">
        <form method="post" action="{{ route('e01.groups.store') }}" class="row g-2">
            @csrf
            <div class="col-md-3"><label class="form-label small" for="g-name">Tên nhóm</label><input class="form-control form-control-sm" id="g-name" name="name" maxlength="120" required></div>
            <div class="col-md-3"><label class="form-label small" for="g-kind">Loại nhóm</label>
                <select class="form-select form-select-sm" id="g-kind" name="kind">@foreach($kinds as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
            <div class="col-md-2"><label class="form-label small" for="g-class">Phân loại (nhóm động)</label>
                <select class="form-select form-select-sm" id="g-class" name="rules[class]"><option value="">—</option>@foreach($classes as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
            <div class="col-md-1"><label class="form-label small" for="g-tier">Hạng</label>
                <select class="form-select form-select-sm" id="g-tier" name="rules[tier]"><option value="">—</option>@foreach($tiers as $t)<option value="{{ $t }}">{{ $t }}</option>@endforeach</select></div>
            <div class="col-md-1"><label class="form-label small" for="g-tag">Nhãn</label><input class="form-control form-control-sm" id="g-tag" name="rules[tag]" maxlength="30"></div>
            <div class="col-md-2"><label class="form-label small" for="g-consent">Đồng ý nhận</label>
                <select class="form-select form-select-sm" id="g-consent" name="rules[consent]"><option value="">—</option><option value="email">Email</option><option value="sms">SMS</option></select></div>
            <div class="col-12"><button class="btn btn-sm btn-primary" type="submit">Tạo nhóm</button> <span class="small text-muted">Thêm khách vào nhóm tĩnh/VIP từ màn danh sách bằng mã khách bên dưới.</span></div>
        </form>
    </div>
</div>
@endif

<div class="card">
    @if($groups->isEmpty())
        <div class="card-body text-center text-muted py-5"><strong>Chưa có dữ liệu</strong><div class="small mt-1">Chưa có nhóm khách hàng nào.</div></div>
    @else
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr><th class="ps-3">Tên nhóm</th><th>Loại</th><th>Điều kiện</th><th class="text-end">Thành viên</th><th class="pe-3"></th></tr></thead>
                <tbody>
                @foreach($groups as $group)
                    <tr>
                        <td class="ps-3"><a href="{{ route('e01.index', ['group_id' => $group->id]) }}">{{ $group->name }}</a></td>
                        <td>{{ $group->kind_label }}</td>
                        <td class="small">@forelse($group->rules_array as $k => $v){{ $k }} = {{ $v }}@if(! $loop->last), @endif @empty—@endforelse</td>
                        <td class="text-end">{{ $group->member_count ?? 'Tự tính' }}</td>
                        <td class="pe-3">
                            @if($canEdit && $group->kind !== 'dynamic')
                                <form method="post" action="{{ route('e01.groups.members.add', $group->id) }}" class="d-flex gap-1">
                                    @csrf
                                    <input class="form-control form-control-sm" name="customer_ids[]" type="number" min="1" placeholder="ID khách" aria-label="ID khách">
                                    <button class="btn btn-sm btn-outline-secondary" type="submit">Thêm</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
