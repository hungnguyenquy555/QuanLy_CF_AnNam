@extends('layouts.metis')
@section('title', 'Đối chiếu công nợ · '.$shop['shop_name'])
@section('topbar', 'Quản lý công nợ')

@section('content')
@php($money = fn (int $v) => \App\Domains\Shared\MoneyService::formatVnd($v))
<x-page-header
    title="Đối chiếu công nợ"
    subtitle="Bảng đối chiếu theo đối tác và kỳ: số dư đầu kỳ, phát sinh tăng, thanh toán và số dư cuối kỳ."
/>

@include('admin.d10._nav')

<div class="card mb-4"><div class="card-body">
    <form method="get" action="{{ route('d10.reconciliation') }}" class="row g-2 align-items-end">
        <div class="col-md-3"><label class="form-label" for="rc-type">Loại đối tác</label>
            <select class="form-select" id="rc-type" name="party_type">
                @foreach($partyTypes as $key => $label)<option value="{{ $key }}" @selected($input['party_type'] === $key)>{{ $label }}</option>@endforeach
            </select></div>
        <div class="col-md-3"><label class="form-label" for="rc-party">Đối tác</label>
            <select class="form-select" id="rc-party" name="party">
                <option value="">— Chọn đối tác —</option>
                @foreach($partyOptions as $type => $options)
                    <optgroup label="{{ $partyTypes[$type] }}">
                        @foreach($options as $option)<option value="{{ $option['value'] }}" @selected($input['party'] === $option['value'] && $input['party_type'] === $type)>{{ $option['label'] }}</option>@endforeach
                    </optgroup>
                @endforeach
            </select></div>
        <div class="col-md-2"><label class="form-label" for="rc-from">Từ ngày</label><input class="form-control" id="rc-from" type="date" name="from" value="{{ $input['from'] }}"></div>
        <div class="col-md-2"><label class="form-label" for="rc-to">Đến ngày</label><input class="form-control" id="rc-to" type="date" name="to" value="{{ $input['to'] }}"></div>
        <div class="col-md-2"><button class="btn btn-primary w-100" type="submit">Lập bảng đối chiếu</button></div>
    </form>
</div></div>

<div class="card">
    @if($result === null)
        <div class="card-body text-center text-muted py-5"><strong>Chưa có dữ liệu</strong><div class="small mt-1">Chọn đối tác và kỳ để lập bảng đối chiếu.</div></div>
    @else
        <div class="card-header"><h2 class="h6 mb-0">{{ $partyTypes[$result['party_type']] }}: {{ $result['party_label'] }} · {{ \App\Support\VnDate::show($result['from']) }} → {{ \App\Support\VnDate::show($result['to']) }}</h2></div>
        <div class="table-responsive"><table class="table table-sm mb-0">
            <thead><tr><th class="ps-3">Ngày</th><th>Chứng từ</th><th class="text-end">Phát sinh tăng</th><th class="text-end">Thanh toán / giảm</th><th class="text-end pe-3">Số dư</th></tr></thead>
            <tbody>
                <tr class="table-light"><td class="ps-3" colspan="4">Số dư đầu kỳ</td><td class="text-end pe-3 fw-semibold">{{ $money($result['opening']) }}</td></tr>
                @forelse($result['lines'] as $line)
                    <tr>
                        <td class="ps-3">{{ \App\Support\VnDate::show($line['date']) }}</td>
                        <td>{{ $line['document'] }}</td>
                        <td class="text-end">{{ $line['increase'] ? $money($line['increase']) : '' }}</td>
                        <td class="text-end">{{ $line['decrease'] ? $money($line['decrease']) : '' }}</td>
                        <td class="text-end pe-3">{{ $money($line['balance']) }}</td>
                    </tr>
                @empty
                    <tr><td class="ps-3 text-muted" colspan="5">Không có phát sinh trong kỳ.</td></tr>
                @endforelse
                <tr class="table-light fw-semibold"><td class="ps-3" colspan="2">Cộng phát sinh / Số dư cuối kỳ</td><td class="text-end">{{ $money($result['increase']) }}</td><td class="text-end">{{ $money($result['decrease']) }}</td><td class="text-end pe-3">{{ $money($result['closing']) }}</td></tr>
            </tbody>
        </table></div>
    @endif
</div>
@endsection
