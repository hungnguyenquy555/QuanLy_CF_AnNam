@use('App\Domains\Management\Services\D13_Report\ReportScope')
<x-profit-bridge :steps="[
    ['label' => 'Doanh thu thuần', 'amount' => $profit['net_revenue'], 'total' => true],
    ['label' => 'Giá vốn hàng bán', 'amount' => $profit['cogs']],
    ['label' => 'Lợi nhuận gộp', 'amount' => $profit['gross_profit'], 'total' => true, 'note' => 'Biên gộp '.ReportScope::formatBp($profit['gross_margin_bp'])],
    ['label' => 'Chi phí hoạt động', 'amount' => $profit['operating_expenses']],
    ['label' => 'Hao hụt', 'amount' => $profit['waste']],
    ['label' => 'Lợi nhuận hoạt động', 'amount' => $profit['operating_profit'], 'total' => true, 'note' => 'Biên hoạt động '.ReportScope::formatBp($profit['operating_margin_bp'])],
]"/>
