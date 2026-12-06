<div class="card mb-4">
    <div class="card-body">
        <form method="get" class="row g-2 align-items-end">
            @isset($direction)
                <input type="hidden" name="direction" value="{{ $direction }}">
            @endisset
            <div class="col-md-3">
                <label class="form-label small" for="d09-from">Từ ngày</label>
                <input class="form-control form-control-sm" id="d09-from" type="date" name="from_date" value="{{ $fromDate }}">
            </div>
            <div class="col-md-3">
                <label class="form-label small" for="d09-to">Đến ngày</label>
                <input class="form-control form-control-sm" id="d09-to" type="date" name="to_date" value="{{ $toDate }}">
            </div>
            <div class="col-md-3">
                <label class="form-label small" for="d09-fund">Quỹ</label>
                <select class="form-select form-select-sm" id="d09-fund" name="fund">
                    <option value="">Tất cả quỹ</option>
                    @foreach($funds as $code => $name)
                        <option value="{{ $code }}" @selected($fund === $code)>{{ $name }} ({{ $code }})</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button class="btn btn-sm btn-primary flex-grow-1" type="submit">Xem</button>
                <a class="btn btn-sm btn-outline-secondary" href="{{ route('d09.export', array_filter(['from_date' => $fromDate, 'to_date' => $toDate, 'fund' => $fund])) }}"><i class="bi bi-download"></i> Xuất sổ quỹ</a>
            </div>
        </form>
    </div>
</div>
