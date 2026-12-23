@extends('layouts.metis')
@section('title', 'Lịch sử phục vụ '.$table->name.' · '.$shop['shop_name'])
@section('topbar', 'Lịch sử phục vụ · '.$table->name)

@section('content')
<x-page-header title="Lịch sử phục vụ · {{ $table->name }}" subtitle="Tra cứu các phiên phục vụ và hóa đơn trước đây của bàn." :back="['url' => route('b02.tables.show', $table->id), 'label' => 'Chi tiết bàn']">
</x-page-header>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h2 class="h6 mb-0">Danh sách phiên phục vụ</h2>
        <span class="badge text-bg-light border">{{ $sessions->total() }} phiên</span>
    </div>
    <div class="card-body">
        @if($sessions->isEmpty())
            <p class="text-muted mb-0">Chưa có dữ liệu</p>
        @else
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Phiên</th>
                            <th>Mã đơn</th>
                            <th>Mở lúc</th>
                            <th>Đóng lúc</th>
                            <th>Thời lượng</th>
                            <th>Người mở / đóng</th>
                            <th class="text-end">Tổng tiền</th>
                            <th class="text-end">Còn nợ</th>
                            <th>Trạng thái</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($sessions as $s)
                            <tr>
                                <td>#{{ $s->id }}</td>
                                <td>{{ $s->order_code ?: '—' }}</td>
                                <td>{{ \Carbon\Carbon::parse($s->created_at)->format('d/m/Y H:i') }}</td>
                                <td>{{ $s->closed_at ? \Carbon\Carbon::parse($s->closed_at)->format('d/m/Y H:i') : 'Đang mở' }}</td>
                                <td>{{ $s->duration_label }}</td>
                                <td>{{ $s->opened_by_name ?: '—' }} / {{ $s->closed_by_name ?: '—' }}</td>
                                <td class="text-end">{{ $s->money ? \App\Domains\Shared\MoneyService::formatVnd($s->money['payable']) : '0 ₫' }}</td>
                                <td class="text-end">{{ $s->money ? \App\Domains\Shared\MoneyService::formatVnd($s->money['outstanding']) : '0 ₫' }}</td>
                                <td><span class="badge bg-light text-dark border">{{ ['open' => 'Đang ngồi', 'closed' => 'Đã đóng'][$s->status] ?? $s->status }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="mt-3">
                {{ $sessions->links() }}
            </div>
        @endif
    </div>
</div>
@endsection
