@extends('layouts.metis')
@section('title', 'Danh sách kho · '.$shop['shop_name'])
@section('topbar', 'Quản lý kho')
@section('content')
<x-page-header title="Danh sách kho" subtitle="Kho / khu vực lưu trữ, cơ sở và trạng thái hoạt động." />

@include('ops.c04._nav')

@if($canApprove)
    <div class="card mb-3">
        <div class="card-header"><h2 class="h6 mb-0">Thêm kho / khu vực</h2></div>
        <div class="card-body">
            <form method="post" action="{{ route('c04.warehouses.store') }}" class="row g-2 align-items-end">
                @csrf
                <div class="col-md-2">
                    <label class="form-label" for="c04-wh-code">Mã kho</label>
                    <input class="form-control" id="c04-wh-code" name="code" maxlength="30" placeholder="VD: KHO-BAR">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="c04-wh-name">Tên kho *</label>
                    <input class="form-control" id="c04-wh-name" name="name" maxlength="100" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="c04-wh-branch">Cơ sở</label>
                    <select class="form-select" id="c04-wh-branch" name="branch_id">
                        @foreach($branches as $branch)
                            <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2 form-check ms-2">
                    <input class="form-check-input" type="checkbox" value="1" id="c04-wh-default" name="is_default">
                    <label class="form-check-label" for="c04-wh-default">Kho mặc định</label>
                </div>
                <div class="col-md-auto"><button class="btn btn-primary">Thêm kho</button></div>
            </form>
        </div>
    </div>
@endif

<div class="card">
    <div class="card-body p-0">
        @if($warehouses->isEmpty())
            <div class="empty-state"><strong>Chưa có dữ liệu</strong><span>Chưa có kho nào.</span></div>
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Mã</th><th>Tên kho</th><th>Cơ sở</th><th>Trạng thái</th><th class="text-end">Số lô còn tồn</th><th class="text-end">Số nguyên liệu</th><th></th></tr></thead>
                    <tbody>
                        @foreach($warehouses as $warehouse)
                            <tr>
                                <td>{{ $warehouse->code ?? '—' }}</td>
                                <td>{{ $warehouse->name }} @if($warehouse->is_default)<span class="badge text-bg-primary">Mặc định</span>@endif</td>
                                <td>{{ $warehouse->branch_name ?? '—' }}</td>
                                <td>{!! $warehouse->active ? '<span class="badge text-bg-success">Hoạt động</span>' : '<span class="badge text-bg-secondary">Ngừng</span>' !!}</td>
                                <td class="text-end">{{ $warehouse->lots_count }}</td>
                                <td class="text-end">{{ $warehouse->ingredient_count }}</td>
                                <td class="text-end">
                                    @if($canApprove)
                                        <form method="post" action="{{ route('c04.warehouses.toggle', $warehouse->id) }}" class="d-inline">
                                            @csrf
                                            <input type="hidden" name="active" value="{{ $warehouse->active ? 0 : 1 }}">
                                            <button class="btn btn-sm btn-outline-{{ $warehouse->active ? 'secondary' : 'success' }}">{{ $warehouse->active ? 'Ngừng' : 'Mở lại' }}</button>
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
</div>
@endsection
