@use('App\Domains\Management\Services\D13_Report\ReportExportService')
@use('App\Domains\Management\Services\D13_Report\ReportScope')
@use('App\Domains\Shared\MoneyService')
@use('App\Support\VnDate')
@php
    $table = app(ReportExportService::class)->buildTable($section, $report);
    $headers = $table['headers'];
    $rows = $table['rows'] === [[ReportScope::EMPTY_MESSAGE]] ? [] : $table['rows'];
    $isMoney = array_map(fn (string $header): bool => str_contains($header, '(VND)'), $headers);
    $isNumber = array_map(fn (int $column): bool => $column > 0 && $rows !== [] && collect($rows)->every(fn (array $row): bool => is_int($row[$column]) || in_array($row[$column], ['', ReportScope::EMPTY_MESSAGE], true) || preg_match('/^-?[\d.,]+( %)?$/', (string) $row[$column]) === 1), array_keys($headers));
    $cell = fn (mixed $value, int $column): string => match (true) {
        is_int($value) => $isMoney[$column] ? MoneyService::formatVnd($value) : number_format($value, 0, ',', '.'),
        preg_match('/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2})?)?$/', (string) $value) === 1 => VnDate::show($value),
        default => (string) $value,
    };

    // Which two columns the chart above the table draws: [form, name column, value column], matched on the start of the column title.
    $chart = [
        'sales' => ['columns', 'Ngày', 'Doanh thu thuần'], 'daily' => ['columns', 'Ngày', 'Doanh thu thuần'], 'weekly' => ['columns', 'Tuần', 'Doanh thu thuần'],
        'monthly' => ['columns', 'Tháng', 'Doanh thu thuần'], 'quarterly' => ['columns', 'Quý', 'Doanh thu thuần'], 'yearly' => ['columns', 'Tháng', 'Doanh thu thuần'],
        'hourly' => ['columns', 'Khung giờ', 'Doanh thu thuần'], 'staff' => ['bars', 'Nhân viên', 'Doanh thu thuần'], 'products' => ['bars', 'Sản phẩm', 'Doanh thu thuần'],
        'categories' => ['bars', 'Danh mục', 'Doanh thu thuần'], 'channels' => ['bars', 'Kênh', 'Doanh thu thuần'], 'areas' => ['bars', 'Khu vực', 'Doanh thu thuần'],
        'branches' => ['bars', 'Chi nhánh', 'Doanh thu thuần'], 'product_profit' => ['bars', 'Sản phẩm', 'Lợi nhuận gộp'], 'expenses' => ['bars', 'Danh mục', 'Số tiền'],
        'cashflow' => ['bars', 'Quỹ', 'Cuối kỳ'], 'debts' => ['bars', 'Loại', 'Còn nợ'], 'inventory' => ['bars', 'Tên nguyên liệu', 'Giá trị tồn'],
        'consumption' => ['bars', 'Tên nguyên liệu', 'Tổng giá trị'], 'waste' => ['bars', 'Nguyên liệu', 'Giá trị thất thoát'], 'suppliers' => ['bars', 'Tên nhà cung cấp', 'Giá trị mua'],
        'purchasing' => ['bars', 'Nhà cung cấp', 'Giá trị đặt'], 'employees' => ['bars', 'Họ và tên', 'Phút làm'], 'attendance' => ['bars', 'Nhân viên', 'Phút thường'],
        'payroll' => ['bars', 'Nhân viên', 'Thực nhận'], 'customers' => ['bars', 'Khách hàng', 'Doanh thu thuần'], 'loyalty' => ['bars', 'Hạng', 'Số thành viên'],
        'promotions' => ['bars', 'Chương trình', 'Giá trị giảm'], 'vouchers' => ['bars', 'Mã voucher', 'Lượt dùng trong kỳ'], 'cancellations' => ['bars', 'Lý do', 'Giá trị'],
        'refunds' => ['bars', 'Lý do', 'Số tiền hoàn'], 'payment_methods' => ['bars', 'Phương thức', 'Thực thu'], 'kitchen' => ['bars', 'Nhân viên', 'Số món'],
        'tables' => ['bars', 'Bàn', 'Số phiên'], 'reviews' => ['bars', 'Loại', 'Số lượng'],
    ][$section] ?? null;
    $columnOf = fn (string $start): ?int => collect($headers)->search(fn (string $header): bool => str_starts_with($header, $start)) ?: null;
    $points = [];
    $valueColumn = $chart === null ? null : $columnOf($chart[2]);
    if ($valueColumn !== null) {
        $nameColumn = collect($headers)->search(fn (string $header): bool => str_starts_with($header, $chart[1])) ?: 0;
        foreach ($rows as $row) {
            if (! is_int($row[$valueColumn])) { continue; }
            $name = trim((string) $row[$nameColumn]) ?: 'Không ghi';
            $points[$chart[0] === 'columns' ? count($points) : $name] = ['label' => $name, 'value' => $row[$valueColumn] + ($chart[0] === 'bars' ? ($points[$name]['value'] ?? 0) : 0)];
        }
        if ($chart[0] === 'bars') {
            $points = collect($points)->filter(fn (array $point): bool => $point['value'] !== 0)->sortByDesc('value')->values()->all();
        }
        if (collect($points)->where('value', '!==', 0)->count() < 2) { $points = []; }
    }
    $title = fn (int $column): string => trim(str_replace('(VND)', '', $headers[$column]));

    $summed = in_array($section, ['sales', 'daily', 'weekly', 'monthly', 'quarterly', 'yearly', 'hourly', 'staff', 'products', 'categories', 'channels', 'areas', 'branches', 'payment_methods'], true) && count($rows) > 1;
    $sum = fn (int $column): string => $column > 0 && ! str_starts_with($headers[$column], 'Kỳ trước') && ! str_starts_with($headers[$column], 'Chênh lệch') && collect($rows)->every(fn (array $row): bool => is_int($row[$column]))
        ? $cell(array_sum(array_column($rows, $column)), $column) : '';
    $profit = match ($section) { 'finance' => $report['data']['store_profit'], 'store_profit' => $report['data'], default => null };
@endphp
@if($profit)
    <div class="card mb-3">
        <div class="card-header"><h2 class="h6 mb-0">Từ doanh thu đến lợi nhuận</h2></div>
        <div class="card-body">@include('admin.d13._profit')</div>
    </div>
@endif
@if($points !== [])
    <div class="card mb-3">
        <div class="card-header"><h2 class="h6 mb-0">{{ $title($valueColumn) }}{{ $chart[0] === 'bars' && count($points) > 10 ? ' · 10 dòng cao nhất trong '.count($points) : '' }}</h2></div>
        @if($chart[0] === 'columns')
            <div class="card-body"><x-column-chart :label="$title($valueColumn)" :money="$isMoney[$valueColumn]" :points="array_map(fn ($point) => ['label' => preg_match('#^\d{2}/\d{2}/\d{4}$#', $point['label']) === 1 ? substr($point['label'], 0, 5) : $point['label'], 'title' => $point['label'], 'values' => [$point['value']]], $points)"/></div>
        @else
            <x-rank-bars :money="$isMoney[$valueColumn]" :rows="array_slice($points, 0, 10)"/>
        @endif
    </div>
@endif
<div class="card">
    <div class="card-header d-flex"><h2 class="h6 mb-0 me-auto">Bảng số liệu</h2><span class="dash-note">{{ count($rows) }} dòng</span></div>
    @if($rows === [])
        <div class="dash-empty"><strong>{{ ReportScope::EMPTY_MESSAGE }}</strong>Thử chọn kỳ khác hoặc bỏ bớt điều kiện lọc.</div>
    @else
        <div class="table-responsive"><table class="table table-hover align-middle mb-0 report-table">
            <thead><tr>@foreach($headers as $column => $header)<th @class(['ps-4' => $loop->first, 'pe-4' => $loop->last, 'is-number' => $isNumber[$column]])>{{ $title($column) }}</th>@endforeach</tr></thead>
            <tbody>
            @foreach($rows as $row)
                <tr>@foreach($row as $column => $value)<td @class(['ps-4' => $loop->first, 'pe-4' => $loop->last, 'is-number' => $isNumber[$column], 'text-danger' => is_int($value) && $value < 0])>{{ $cell($value, $column) }}</td>@endforeach</tr>
            @endforeach
            </tbody>
            @if($summed)<tfoot><tr>@foreach($headers as $column => $header)<td @class(['ps-4' => $loop->first, 'pe-4' => $loop->last, 'is-number' => $isNumber[$column]])>{{ $loop->first ? 'Tổng cộng' : $sum($column) }}</td>@endforeach</tr></tfoot>@endif
        </table></div>
    @endif
</div>
