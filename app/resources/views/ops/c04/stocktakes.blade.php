@extends('layouts.metis')
@section('title', 'Kiểm kê & điều chỉnh · '.$shop['shop_name'])
@section('topbar', 'Quản lý kho')
@section('content')
@php
    use App\Domains\Operations\Services\C04_Inventory\StocktakeService;
@endphp

<x-page-header title="Kiểm kê & điều chỉnh tồn" subtitle="Kiểm kê định kỳ / đột xuất, so sánh tồn thực tế với hệ thống, đề nghị điều chỉnh và quản lý phê duyệt ghi sổ một lần." />

@include('ops.c04._nav')

@if($canManage)
    <div class="row g-3 mb-3">
        <div class="col-lg-5">
            <div class="card h-100">
                <div class="card-header"><h2 class="h6 mb-0">Mở phiên kiểm kê</h2></div>
                <div class="card-body">
                    <form method="post" action="{{ route('c04.stocktakes.store') }}" class="row g-2">
                        @csrf
                        <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                        <div class="col-md-6">
                            <label class="form-label" for="c04-st-kind">Loại *</label>
                            <select class="form-select" id="c04-st-kind" name="kind">
                                <option value="periodic">Kiểm kê định kỳ</option>
                                <option value="adhoc">Kiểm kê đột xuất</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="c04-st-wh">Kho *</label>
                            <select class="form-select" id="c04-st-wh" name="warehouse_id">
                                @foreach($warehouses as $warehouse)
                                    <option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="c04-st-cat">Phạm vi nhóm</label>
                            <select class="form-select" id="c04-st-cat" name="category">
                                <option value="">Toàn bộ nguyên liệu</option>
                                @foreach($categories as $category)
                                    <option value="{{ $category }}">{{ $category }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="c04-st-reason">Lý do / kỳ kiểm</label>
                            <input class="form-control" id="c04-st-reason" name="reason" maxlength="200" placeholder="Bắt buộc với kiểm kê đột xuất">
                        </div>
                        <div class="col-12"><button class="btn btn-primary">Mở phiên</button></div>
                    </form>
                </div>
            </div>
        </div>
        <div class="col-lg-7">
            <div class="card h-100">
                <div class="card-header"><h2 class="h6 mb-0">Đề nghị điều chỉnh tồn kho</h2></div>
                <div class="card-body">
                    <form method="post" action="{{ route('c04.adjustments.store') }}" class="row g-2">
                        @csrf
                        <input type="hidden" name="request_key" value="{{ \Illuminate\Support\Str::uuid() }}">
                        <div class="col-md-4">
                            <label class="form-label" for="c04-adj-wh">Kho *</label>
                            <select class="form-select" id="c04-adj-wh" name="warehouse_id">
                                @foreach($warehouses as $warehouse)
                                    <option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-8">
                            <label class="form-label" for="c04-adj-reason">Lý do *</label>
                            <input class="form-control" id="c04-adj-reason" name="reason" maxlength="200" required>
                        </div>
                        @for($i = 0; $i < 3; $i++)
                            <div class="col-md-6">
                                <select class="form-select form-select-sm" name="lines[{{ $i }}][ingredient_id]" aria-label="Nguyên liệu dòng {{ $i + 1 }}">
                                    <option value="">—</option>
                                    @foreach($ingredients as $ingredient)
                                        <option value="{{ $ingredient->id }}">{{ $ingredient->name }} ({{ $ingredient->unit }})</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6">
                                <input class="form-control form-control-sm" name="lines[{{ $i }}][change]" inputmode="decimal" placeholder="Chênh lệch, VD: -0,5 hoặc 2" aria-label="Chênh lệch dòng {{ $i + 1 }}">
                            </div>
                        @endfor
                        <div class="col-12"><button class="btn btn-primary">Gửi đề nghị</button></div>
                    </form>
                </div>
            </div>
        </div>
    </div>
@endif

<div class="card mb-3">
    <div class="card-header"><h2 class="h6 mb-0">Lịch kiểm kê định kỳ</h2></div>
    <div class="card-body">
        @if($canApprove)
            <form method="post" action="{{ route('c04.schedules.store') }}" class="row g-2 align-items-end mb-3">
                @csrf
                <div class="col-md-3">
                    <label class="form-label" for="c04-sch-wh">Kho *</label>
                    <select class="form-select" id="c04-sch-wh" name="warehouse_id">
                        @foreach($warehouses as $warehouse)
                            <option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="c04-sch-freq">Tần suất *</label>
                    <select class="form-select" id="c04-sch-freq" name="frequency">
                        @foreach(\App\Domains\Operations\Services\C04_Inventory\StocktakeScheduleService::FREQUENCIES as $value => $label)
                            <option value="{{ $value }}" @selected($value === 'monthly')>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="c04-sch-day">Ngày trong kỳ</label>
                    <input class="form-control" id="c04-sch-day" name="day_of_period" type="number" min="1" max="28" value="1" title="Thứ trong tuần (1 = Thứ Hai) hoặc ngày trong tháng (1–28)">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="c04-sch-cat">Phạm vi nhóm</label>
                    <select class="form-select" id="c04-sch-cat" name="category">
                        <option value="">Toàn bộ nguyên liệu</option>
                        @foreach($categories as $category)
                            <option value="{{ $category }}">{{ $category }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2"><button class="btn btn-outline-primary w-100">Thêm lịch</button></div>
            </form>
        @endif
        @if($schedules->isEmpty())
            <p class="text-muted mb-0">Chưa có lịch kiểm kê định kỳ. Hệ thống tự mở phiên kiểm đếm vào ngày đến hạn.</p>
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Kho</th><th>Tần suất</th><th>Ngày trong kỳ</th><th>Phạm vi</th><th>Lần mở gần nhất</th><th>Trạng thái</th><th></th></tr></thead>
                    <tbody>
                        @foreach($schedules as $schedule)
                            <tr>
                                <td>{{ $schedule->warehouse_name }}</td>
                                <td>{{ \App\Domains\Operations\Services\C04_Inventory\StocktakeScheduleService::FREQUENCIES[$schedule->frequency] ?? $schedule->frequency }}</td>
                                <td>{{ $schedule->frequency === 'daily' ? '—' : $schedule->day_of_period }}</td>
                                <td>{{ $schedule->category ?? 'Toàn bộ' }}</td>
                                <td>{{ $schedule->last_opened_for ? \Illuminate\Support\Carbon::parse($schedule->last_opened_for)->format('d/m/Y') : '—' }}</td>
                                <td>{{ $schedule->active ? 'Đang chạy' : 'Đã tắt' }}</td>
                                <td class="text-end">
                                    @if($canApprove && $schedule->active)
                                        <form method="post" action="{{ route('c04.schedules.deactivate', $schedule->id) }}">@csrf<button class="btn btn-sm btn-outline-danger">Tắt</button></form>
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

<div class="card">
    <div class="card-body p-0">
        @if($stocktakes->isEmpty())
            <div class="empty-state"><strong>Chưa có dữ liệu</strong><span>Chưa có phiên kiểm kê hoặc đề nghị điều chỉnh nào.</span></div>
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Mã</th><th>Loại</th><th>Kho</th><th>Lý do / phạm vi</th><th class="text-end">Dòng chênh lệch</th><th>Trạng thái</th><th>Người lập</th><th>Người duyệt</th></tr></thead>
                    <tbody>
                        @foreach($stocktakes as $stocktake)
                            <tr>
                                <td><a href="{{ route('c04.stocktakes.show', $stocktake->id) }}">{{ $stocktake->code }}</a></td>
                                <td>{{ StocktakeService::KINDS[$stocktake->kind] ?? $stocktake->kind }}</td>
                                <td>{{ $stocktake->warehouse_name }}</td>
                                <td>{{ $stocktake->reason }}</td>
                                <td class="text-end">{{ $stocktake->diff_lines }}</td>
                                <td>{{ StocktakeService::STATUSES[$stocktake->status] ?? $stocktake->status }}</td>
                                <td>{{ $stocktake->creator_name }}</td>
                                <td>{{ $stocktake->approver_name ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
@endsection
