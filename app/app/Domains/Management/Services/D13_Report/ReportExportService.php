<?php

namespace App\Domains\Management\Services\D13_Report;

/**
 * D13.42 — Xuất báo cáo Excel (.xlsx thuần PHP ZipArchive+XML) và CSV (UTF-8 BOM, chống CSV formula injection).
 *
 * Tuyệt đối lọc bỏ toàn bộ cột giá vốn, lợi nhuận, chi phí tài chính, lương, giá trị tồn nếu `$canViewCost = false`.
 */
final class ReportExportService
{
    /**
     * @param  array<string, mixed>  $reportPayload
     * @return array{filename_base: string, sheet_name: string, title: string, meta_rows: list<list<string>>, headers: list<string>, rows: list<list<string|int>>}
     */
    public function buildTable(string $section, array $reportPayload): array
    {
        $meta = $reportPayload['metadata'];
        $canViewCost = (bool) ($reportPayload['can_view_cost'] ?? false);
        $title = 'Báo cáo D13 — '.($reportPayload['section_title'] ?? $section);

        $metaRows = [
            [$title],
            ['Kỳ báo cáo: '.$meta['from'].' đến '.$meta['to'].' (Múi giờ: '.$meta['timezone'].')'],
            ['Bộ lọc: Cơ sở='.$meta['filters']['branch_name'].' | Kênh='.$meta['filters']['channel_label'].' | Nguồn='.$meta['filters']['source_label']],
            ['Trạng thái: '.($meta['provisional'] ? 'Tạm tính' : 'Đã qua ngày kết thúc').' | Xuất lúc: '.$meta['generated_at']],
            [],
        ];

        [$headers, $rows] = $this->extractHeadersAndRows($section, $reportPayload, $canViewCost);

        if ($rows === []) {
            $rows = [[ReportScope::EMPTY_MESSAGE]];
        }

        $filenameBase = sprintf('bao-cao-%s-%s-den-%s', str_replace('_', '-', $section), $meta['from'], $meta['to']);

        return [
            'filename_base' => $filenameBase,
            'sheet_name' => 'BaoCaoD13',
            'title' => $title,
            'meta_rows' => $metaRows,
            'headers' => $headers,
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $reportPayload
     */
    public function toCsv(string $section, array $reportPayload): string
    {
        $table = $this->buildTable($section, $reportPayload);
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");

        foreach ($table['meta_rows'] as $row) {
            fputcsv($handle, array_map(fn ($v): string => self::escapeCell((string) $v), $row), ',', '"', '');
        }
        fputcsv($handle, array_map(fn ($v): string => self::escapeCell((string) $v), $table['headers']), ',', '"', '');
        foreach ($table['rows'] as $row) {
            fputcsv($handle, array_map(fn ($v): string => is_int($v) ? (string) $v : self::escapeCell((string) $v), $row), ',', '"', '');
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * @param  array<string, mixed>  $reportPayload
     */
    public function toXlsx(string $section, array $reportPayload): string
    {
        abort_unless(class_exists(\ZipArchive::class), 500, 'Máy chủ chưa hỗ trợ ZipArchive để xuất XLSX.');

        $table = $this->buildTable($section, $reportPayload);
        $allRows = [];
        foreach ($table['meta_rows'] as $mr) {
            $allRows[] = ['type' => 'meta', 'cells' => $mr];
        }
        $allRows[] = ['type' => 'header', 'cells' => $table['headers']];
        foreach ($table['rows'] as $dr) {
            $allRows[] = ['type' => 'data', 'cells' => $dr];
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'd13_xlsx_');
        $zip = new \ZipArchive();
        $zip->open($tmpFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/contenttypes">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'</Types>');

        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');

        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>');

        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="'.$table['sheet_name'].'" sheetId="1" r:id="rId1"/></sheets>'
            .'</workbook>');

        // Style 0: default, Style 1: integer #,##0, Style 2: bold header/title
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="2">'
            .'<font><sz val="11"/><name val="Calibri"/></font>'
            .'<font><b/><sz val="11"/><name val="Calibri"/></font>'
            .'</fonts>'
            .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="3">'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="3" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            .'</cellXfs>'
            .'</styleSheet>');

        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';

        foreach ($allRows as $rowIdx => $entry) {
            $r = $rowIdx + 1;
            $rowType = $entry['type'];
            $cells = $entry['cells'];
            if ($cells === []) {
                $sheetXml .= '<row r="'.$r.'"/>';
                continue;
            }
            $sheetXml .= '<row r="'.$r.'">';
            foreach (array_values($cells) as $colIdx => $val) {
                $colRef = self::colLetter($colIdx).$r;
                if (is_int($val)) {
                    $sheetXml .= '<c r="'.$colRef.'" s="1" t="n"><v>'.$val.'</v></c>';
                } else {
                    $safe = self::escapeCell((string) $val);
                    $escaped = htmlspecialchars($safe, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                    $styleAttr = $rowType === 'header' || ($rowType === 'meta' && $rowIdx === 0) ? ' s="2"' : '';
                    $sheetXml .= '<c r="'.$colRef.'"'.$styleAttr.' t="inlineStr"><is><t>'.$escaped.'</t></is></c>';
                }
            }
            $sheetXml .= '</row>';
        }
        $sheetXml .= '</sheetData></worksheet>';
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
        $zip->close();

        $binary = (string) file_get_contents($tmpFile);
        @unlink($tmpFile);

        return $binary;
    }

    /**
     * Chống CSV/Excel formula injection (=, +, -, @, \t, \r).
     */
    public static function escapeCell(string $cell): string
    {
        if ($cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$cell;
        }

        return $cell;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: list<string>, 1: list<list<string|int>>}
     */
    private function extractHeadersAndRows(string $section, array $payload, bool $canViewCost): array
    {
        if ($section === 'compare') {
            $headers = ['Chỉ tiêu', 'Kỳ A ('.$payload['period_a']['from'].'..'.$payload['period_a']['to'].')', 'Kỳ B ('.$payload['period_b']['from'].'..'.$payload['period_b']['to'].')', 'Chênh lệch', 'Tỷ lệ thay đổi'];
            $rows = [];
            foreach ($payload['metrics'] as $m) {
                $rows[] = [
                    (string) $m['label'],
                    $m['period_a'] !== null ? (int) $m['period_a'] : 'Chưa có dữ liệu',
                    $m['period_b'] !== null ? (int) $m['period_b'] : 'Chưa có dữ liệu',
                    (int) $m['diff'],
                    (string) $m['change_label'],
                ];
            }

            return [$headers, $rows];
        }

        if ($section === 'overview') {
            $s = $payload['sales']['summary'];
            $rows = [
                ['Số đơn hoàn tất', (int) $s['completed_orders'], 'đơn'],
                ['Tiền món (trước giảm/hoàn)', (int) $s['gross'], 'VND'],
                ['Giảm giá', (int) $s['discounts'], 'VND'],
                ['Hoàn tiền trừ doanh thu', (int) $s['revenue_refunds'], 'VND'],
                ['Doanh thu thuần', (int) $s['net_revenue'], 'VND'],
                ['Giá trị trung bình / đơn', $s['average_order_value'] !== null ? (int) $s['average_order_value'] : 'Chưa có dữ liệu', 'VND'],
                ['Số món bán hợp lệ', (int) $s['items_sold'], 'món'],
                ['Số món hoàn', (int) $s['items_returned'], 'món'],
                ['Số đơn hủy', (int) $payload['operations']['cancellations']['cancelled_orders_count'], 'đơn'],
                ['Khách hàng mới trong kỳ', (int) $payload['hr_customer']['customers']['new_customers_count'], 'khách'],
                ['Khách hàng quay lại trong kỳ', (int) $payload['hr_customer']['customers']['returning_customers_count'], 'khách'],
            ];

            if ($canViewCost && isset($payload['finance'])) {
                $sp = $payload['finance']['store_profit'];
                $cf = $payload['finance']['cashflow']['totals'];
                $debts = $payload['finance']['debts'];
                $pay = $payload['hr_customer']['payroll'];
                $rows[] = ['Giá vốn hàng bán (thực tế)', (int) $sp['cogs'], 'VND'];
                $rows[] = ['Lợi nhuận gộp', (int) $sp['gross_profit'], 'VND'];
                $rows[] = ['Chi phí hoạt động', (int) $sp['operating_expenses'], 'VND'];
                $rows[] = ['Thất thoát / hao hụt', (int) $sp['waste'], 'VND'];
                $rows[] = ['Lợi nhuận hoạt động', (int) $sp['operating_profit'], 'VND'];
                $rows[] = ['Dòng tiền thuần trong kỳ', (int) $cf['net'], 'VND'];
                $rows[] = ['Số dư quỹ cuối kỳ', (int) $cf['closing'], 'VND'];
                $rows[] = ['Công nợ phải thu', (int) $debts['receivable_total'], 'VND'];
                $rows[] = ['Công nợ phải trả (gồm NCC)', (int) $debts['payable_total'], 'VND'];
                $rows[] = ['Tổng lương thực nhận kỳ', (int) $pay['total_net'], 'VND'];
            }

            return [['Chỉ tiêu', 'Giá trị', 'Đơn vị'], $rows];
        }

        $d = $payload['data'] ?? [];

        return match ($section) {
            'sales', 'daily' => [
                ['Ngày', 'Số đơn', 'Tiền món (VND)', 'Giảm giá (VND)', 'Hoàn trừ doanh thu (VND)', 'Doanh thu thuần (VND)'],
                array_map(fn (array $r): array => [$r['label'], (int) $r['orders'], (int) $r['gross'], (int) $r['discounts'], (int) $r['refunds'], (int) $r['net_revenue']], $section === 'sales' ? $d['by_day'] : $d['rows']),
            ],
            'weekly' => [
                ['Tuần', 'Từ ngày', 'Đến ngày', 'Số đơn', 'Tiền món (VND)', 'Giảm giá (VND)', 'Hoàn tiền (VND)', 'Doanh thu thuần (VND)'],
                array_map(fn (array $r): array => [$r['label'], $r['from'], $r['to'], (int) $r['orders'], (int) $r['gross'], (int) $r['discounts'], (int) $r['refunds'], (int) $r['net_revenue']], $d['rows']),
            ],
            'monthly' => [
                ['Tháng', 'Số đơn', 'Tiền món (VND)', 'Giảm giá (VND)', 'Hoàn tiền (VND)', 'Doanh thu thuần (VND)', 'Kỳ trước (VND)', 'Chênh lệch (VND)', 'Tỷ lệ'],
                array_map(fn (array $r): array => [$r['label'], (int) $r['orders'], (int) $r['gross'], (int) $r['discounts'], (int) $r['refunds'], (int) $r['net_revenue'], (int) $r['prev_net_revenue'], (int) $r['diff'], $r['change_label']], $d['rows']),
            ],
            'quarterly' => [
                ['Quý', 'Số đơn', 'Tiền món (VND)', 'Giảm giá (VND)', 'Hoàn tiền (VND)', 'Doanh thu thuần (VND)'],
                array_map(fn (array $r): array => [$r['label'], (int) $r['orders'], (int) $r['gross'], (int) $r['discounts'], (int) $r['refunds'], (int) $r['net_revenue']], $d['rows']),
            ],
            'yearly' => [
                ['Tháng', 'Số đơn', 'Tiền món (VND)', 'Giảm giá (VND)', 'Hoàn tiền (VND)', 'Doanh thu thuần (VND)'],
                array_map(fn (array $r): array => [$r['label'], (int) $r['orders'], (int) $r['gross'], (int) $r['discounts'], (int) $r['refunds'], (int) $r['net_revenue']], $d['months_12']),
            ],
            'hourly' => [
                ['Khung giờ ('.$d['timestamp_basis'].')', 'Số đơn', 'Tiền món (VND)', 'Giảm giá (VND)', 'Hoàn tiền (VND)', 'Doanh thu thuần (VND)'],
                array_map(fn (array $r): array => [$r['label'], (int) $r['orders'], (int) $r['gross'], (int) $r['discounts'], (int) $r['refunds'], (int) $r['net_revenue']], $d['rows']),
            ],
            'staff' => [
                ['Nhân viên phụ trách', 'Số đơn', 'Tiền món (VND)', 'Giảm giá (VND)', 'Hoàn tiền (VND)', 'Doanh thu thuần (VND)'],
                array_map(fn (array $r): array => [$r['staff_name'], (int) $r['orders'], (int) $r['gross'], (int) $r['discounts'], (int) $r['refunds'], (int) $r['net_revenue']], $d['rows']),
            ],
            'products' => [
                ['Sản phẩm', 'Danh mục', 'SL bán', 'SL hoàn', 'SL thực', 'Tiền món (VND)', 'Giảm giá phân bổ (VND)', 'Doanh thu thuần (VND)'],
                array_map(fn (array $r): array => [$r['name'], $r['category'], (int) $r['quantity'], (int) $r['returned_quantity'], (int) $r['net_quantity'], (int) $r['gross'], (int) $r['discount'], (int) $r['net_revenue']], $d['rows']),
            ],
            'categories' => [
                ['Danh mục', 'Số lượng', 'Tiền món (VND)', 'Giảm giá (VND)', 'Doanh thu thuần (VND)'],
                array_map(fn (array $r): array => [$r['category'], (int) $r['quantity'], (int) $r['gross'], (int) $r['discount'], (int) $r['net_revenue']], $d['rows']),
            ],
            'channels' => [
                ['Kênh bán hàng', 'Số đơn', 'Tiền món (VND)', 'Giảm giá (VND)', 'Hoàn tiền (VND)', 'Doanh thu thuần (VND)'],
                array_map(fn (array $r): array => [$r['label'], (int) $r['orders'], (int) $r['gross'], (int) $r['discounts'], (int) $r['refunds'], (int) $r['net_revenue']], $d['channels']),
            ],
            'areas' => [
                ['Khu vực bàn', 'Số đơn', 'Tiền món (VND)', 'Giảm giá (VND)', 'Hoàn tiền (VND)', 'Doanh thu thuần (VND)'],
                array_map(fn (array $r): array => [$r['area'], (int) $r['orders'], (int) $r['gross'], (int) $r['discounts'], (int) $r['refunds'], (int) $r['net_revenue']], $d['rows']),
            ],
            'branches' => [
                ['Chi nhánh', 'Số đơn', 'Tiền món (VND)', 'Giảm giá (VND)', 'Hoàn tiền (VND)', 'Doanh thu thuần (VND)'],
                array_map(fn (array $r): array => [$r['branch_name'], (int) $r['orders'], (int) $r['gross'], (int) $r['discounts'], (int) $r['refunds'], (int) $r['net_revenue']], $d['rows']),
            ],
            'cogs', 'store_profit', 'finance' => [
                ['Chỉ tiêu tài chính', 'Giá trị (VND)'],
                $section === 'cogs'
                    ? [
                        ['Giá vốn thực tế (COGS)', (int) $d['actual_total']],
                        ['Giá vốn ước tính bổ sung', (int) $d['estimated_fallback_total']],
                        ['Tổng giá vốn (gồm ước tính)', (int) $d['total_with_estimate']],
                        ['Số dòng có giá vốn thực', (int) $d['actual_count']],
                        ['Số dòng ước tính', (int) $d['estimated_count']],
                    ]
                    : (function () use ($section, $d): array {
                        $sp = $section === 'finance' ? $d['store_profit'] : $d;

                        return [
                            ['Doanh thu thuần', (int) $sp['net_revenue']],
                            ['Giá vốn hàng bán (thực tế)', (int) $sp['cogs']],
                            ['Lợi nhuận gộp', (int) $sp['gross_profit']],
                            ['Chi phí hoạt động', (int) $sp['operating_expenses']],
                            ['Thất thoát / hao hụt', (int) $sp['waste']],
                            ['Lợi nhuận hoạt động', (int) $sp['operating_profit']],
                            ['Thu nhập khác', (int) $sp['other_income']],
                            ['Lợi nhuận ròng (sau thu nhập khác)', (int) $sp['net_profit']],
                        ];
                    })(),
            ],
            'product_profit' => [
                ['Sản phẩm', 'Danh mục', 'Số lượng', 'Doanh thu thuần (VND)', 'Giá vốn thực (VND)', 'Lợi nhuận gộp (VND)', 'Biên gộp'],
                array_map(fn (array $r): array => [$r['name'], $r['category'], (int) $r['quantity'], (int) $r['net_revenue'], (int) $r['actual_cogs'], (int) $r['gross_profit'], ReportScope::formatBp($r['margin_bp'])], $d['rows']),
            ],
            'expenses' => [
                ['Mã phiếu', 'Ngày phát sinh', 'Danh mục', 'Nhóm bản chất', 'Quỹ', 'Trạng thái', 'Số tiền (VND)', 'Diễn giải'],
                array_map(fn (array $r): array => [$r['voucher_code'], $r['occurred_at'], $r['category_name'], $r['nature_label'], $r['fund'], $r['status'], (int) $r['amount'], $r['description']], $d['vouchers']),
            ],
            'cashflow' => [
                ['Quỹ / Tài khoản', 'Đầu kỳ (VND)', 'Thu thực (VND)', 'Chi thực (VND)', 'Chuyển nội bộ vào (VND)', 'Chuyển nội bộ ra (VND)', 'Thu chi ròng (VND)', 'Cuối kỳ (VND)'],
                array_map(fn (array $r): array => [$r['name'], (int) $r['opening'], (int) $r['in'], (int) $r['out'], (int) $r['internal_in'], (int) $r['internal_out'], (int) $r['net'], (int) $r['closing']], $d['by_fund']),
            ],
            'debts' => [
                ['Nguồn', 'Loại', 'Đối tác', 'Phát sinh (VND)', 'Đã thanh toán (VND)', 'Còn nợ (VND)', 'Hạn thanh toán', 'Nhóm tuổi nợ'],
                array_map(fn (array $r): array => [$r['source'], $r['kind_label'], $r['party_name'], (int) $r['amount'], (int) $r['paid_amount'], (int) $r['remaining'], (string) ($r['due_on'] ?? ''), $r['bucket_label']], $d['open_items']),
            ],
            'inventory' => [
                array_merge(['Mã NL', 'Tên nguyên liệu', 'Đơn vị', 'Tồn thực tế', 'Đang giữ (Reserved)', 'Khả dụng (Available)', 'Ngưỡng cảnh báo'], $canViewCost ? ['Giá vốn BQ', 'Giá trị tồn (VND)'] : []),
                array_map(function (array $r) use ($canViewCost): array {
                    $line = [$r['code'], $r['name'], $r['unit'], $r['on_hand_decimal'], $r['reserved_decimal'], $r['available_decimal'], $r['low_stock_decimal']];
                    if ($canViewCost) {
                        $line[] = (string) $r['avg_cost'];
                        $line[] = (int) $r['stock_value'];
                    }

                    return $line;
                }, $d['rows']),
            ],
            'stock_io' => [
                array_merge(['Mã NL', 'Tên nguyên liệu', 'Đơn vị', 'Đầu kỳ', 'Nhập', 'Xuất', 'Điều chỉnh', 'Cuối kỳ'], $canViewCost ? ['Giá trị đầu kỳ (VND)', 'Giá trị nhập (VND)', 'Giá trị xuất (VND)', 'Giá trị cuối kỳ (VND)'] : []),
                array_map(function (array $r) use ($canViewCost): array {
                    $line = [$r['code'], $r['name'], $r['unit'], $r['opening_decimal'], $r['in_decimal'], $r['out_decimal'], $r['adjust_decimal'], $r['closing_decimal']];
                    if ($canViewCost) {
                        $line[] = (int) $r['opening_value'];
                        $line[] = (int) $r['in_value'];
                        $line[] = (int) $r['out_value'];
                        $line[] = (int) $r['closing_value'];
                    }

                    return $line;
                }, $d['rows']),
            ],
            'consumption' => [
                array_merge(['Mã NL', 'Tên nguyên liệu', 'Đơn vị', 'Bán hàng', 'Hao hụt', 'Nội bộ', 'Sản xuất', 'Tổng xuất'], $canViewCost ? ['Giá trị bán (VND)', 'Giá trị hao hụt (VND)', 'Tổng giá trị (VND)'] : []),
                array_map(function (array $r) use ($canViewCost): array {
                    $line = [$r['code'], $r['name'], $r['unit'], $r['sales']['quantity_decimal'], $r['waste']['quantity_decimal'], $r['internal']['quantity_decimal'], $r['production']['quantity_decimal'], $r['total_decimal']];
                    if ($canViewCost) {
                        $line[] = (int) $r['sales']['cost'];
                        $line[] = (int) $r['waste']['cost'];
                        $line[] = (int) $r['total_cost'];
                    }

                    return $line;
                }, $d['rows']),
            ],
            'waste' => [
                array_merge(['Phân loại', 'Nguyên liệu', 'Đơn vị', 'Số lượng', 'Lý do', 'Thời điểm'], $canViewCost ? ['Giá trị thất thoát (VND)'] : []),
                array_map(function (array $r) use ($canViewCost): array {
                    $line = [$r['category_label'], $r['ingredient_name'], $r['unit'], $r['quantity_decimal'], $r['reason'], $r['created_at']];
                    if ($canViewCost) {
                        $line[] = (int) ($r['cost_amount'] ?? 0);
                    }

                    return $line;
                }, $d['entries']),
            ],
            'stocktakes' => [
                array_merge(['Phiên kiểm kê', 'Trạng thái', 'Kho', 'Mã NL', 'Tên nguyên liệu', 'Đơn vị', 'Lý thuyết', 'Thực đếm', 'Chênh lệch', 'Người duyệt'], $canViewCost ? ['Giá trị chênh lệch (VND)'] : []),
                array_map(function (array $r) use ($canViewCost): array {
                    $line = ['#'.$r['stocktake_id'], $r['status'], $r['warehouse_name'], $r['ingredient_code'], $r['ingredient_name'], $r['unit'], $r['system_decimal'], $r['counted_decimal'], $r['delta_decimal'], $r['approver_name']];
                    if ($canViewCost) {
                        $line[] = (int) ($r['value_delta'] ?? 0);
                    }

                    return $line;
                }, $d['variance_lines']),
            ],
            'suppliers' => [
                array_merge(['Mã NCC', 'Tên nhà cung cấp', 'Số đơn mua', 'Phiếu nhập', 'Phiếu trả', 'Giao đúng hạn', 'SL đã nhận', 'SL đã trả'], $canViewCost ? ['Giá trị mua (VND)', 'Giá trị trả (VND)', 'Đã thanh toán kỳ (VND)', 'Dư nợ hiện tại (VND)'] : []),
                array_map(function (array $r) use ($canViewCost): array {
                    $line = [$r['code'], $r['name'], (int) $r['orders_count'], (int) $r['receipts_count'], (int) $r['returns_count'], (int) $r['on_time_deliveries'], $r['received_decimal'], $r['returned_decimal']];
                    if ($canViewCost) {
                        $line[] = (int) $r['purchased_value'];
                        $line[] = (int) $r['returned_value'];
                        $line[] = (int) $r['paid_in_period'];
                        $line[] = (int) $r['debt_balance'];
                    }

                    return $line;
                }, $d['rows']),
            ],
            'purchasing' => [
                array_merge(['Mã PO', 'Nhà cung cấp', 'Trạng thái', 'SL đặt', 'SL đã nhận', 'SL đã trả', 'Hạn giao'], $canViewCost ? ['Giá trị đặt (VND)', 'Giá trị nhận (VND)', 'Giá trị trả (VND)'] : []),
                array_map(function (array $r) use ($canViewCost): array {
                    $line = [$r['code'], $r['supplier_name'], $r['status_label'], $r['ordered_decimal'], $r['received_decimal'], $r['returned_decimal'], (string) ($r['due_on'] ?? '')];
                    if ($canViewCost) {
                        $line[] = (int) $r['ordered_value'];
                        $line[] = (int) $r['received_value'];
                        $line[] = (int) $r['returned_value'];
                    }

                    return $line;
                }, $d['rows']),
            ],
            'employees' => [
                ['Mã NV', 'Họ và tên', 'Bộ phận', 'Chức vụ', 'Trạng thái', 'Chi nhánh', 'Đơn xử lý', 'Ca mở', 'Phút làm'],
                array_map(fn (array $r): array => [$r['code'], $r['full_name'], $r['department_label'], $r['position'], $r['status_label'], $r['branch_name'], (int) $r['orders_handled'], (int) $r['shifts_opened'], (int) $r['worked_minutes']], $d['rows']),
            ],
            'attendance' => [
                ['Mã NV', 'Nhân viên', 'Số ca', 'Phút thường', 'Phút tăng ca xác nhận', 'Đi muộn', 'Về sớm', 'Vắng', 'Ngày nghỉ phép', 'Điều chỉnh'],
                array_map(fn (array $r): array => [$r['employee_code'], $r['full_name'], (int) $r['worked_shifts'], (int) $r['regular_minutes'], (int) $r['overtime_confirmed_minutes'], (int) $r['late_count'], (int) $r['early_leave_count'], (int) $r['absent_count'], (int) $r['leave_days'], (int) $r['adjustment_count']], $d['rows']),
            ],
            'payroll' => [
                ['Mã NV', 'Nhân viên', 'Phút công', 'Phút OT', 'Lương cơ bản (VND)', 'Tăng ca (VND)', 'Phụ cấp (VND)', 'Thưởng (VND)', 'Tip (VND)', 'Khấu trừ (VND)', 'Tạm ứng (VND)', 'Thực nhận (VND)', 'Đã trả (VND)', 'Còn phải trả (VND)'],
                array_map(fn (array $r): array => [$r['employee_code'], $r['name'], (int) $r['worked_minutes'], (int) $r['overtime_minutes'], (int) $r['base_amount'], (int) $r['overtime_amount'], (int) $r['allowance_amount'], (int) $r['bonus_amount'], (int) $r['tip_amount'], (int) $r['deduction_amount'], (int) $r['advance_amount'], (int) $r['net_amount'], (int) $r['paid_amount'], (int) $r['remaining']], $d['by_employee']),
            ],
            'customers' => [
                ['Phân loại', 'Khách hàng', 'SĐT (che)', 'Giao dịch đầu tiên', 'Số đơn trong kỳ', 'Doanh thu thuần (VND)'],
                array_map(fn (array $r): array => [$r['segment'] === 'new' ? 'Khách mới' : 'Khách quay lại', $r['name'], $r['phone_masked'], $r['first_order_at'], (int) $r['orders_count'], (int) $r['net_revenue']], array_merge($d['new_customers'], $d['returning_customers'])),
            ],
            'loyalty' => [
                ['Hạng thành viên', 'Số thành viên', 'Điểm khả dụng hiện tại', 'Tổng điểm tích lũy'],
                array_map(fn (array $r): array => [$r['label'], (int) $r['members_count'], (int) $r['current_points'], (int) $r['lifetime_points']], $d['tiers']),
            ],
            'promotions' => [
                ['Chương trình khuyến mãi', 'Số đơn áp dụng', 'Tiền món (VND)', 'Giá trị giảm (VND)', 'Doanh thu thuần (VND)'],
                array_map(fn (array $r): array => [$r['name'], (int) $r['orders_count'], (int) $r['gross_revenue'], (int) $r['discount_total'], (int) $r['net_revenue']], $d['rows']),
            ],
            'vouchers' => [
                ['Mã voucher', 'Tên chương trình', 'Trạng thái', 'Giới hạn lượt', 'Tổng lượt dùng', 'Lượt dùng trong kỳ', 'Giảm giá trong kỳ (VND)'],
                array_map(fn (array $r): array => [$r['code'], $r['name'], $r['status_label'], $r['usage_limit'] !== null ? (int) $r['usage_limit'] : 'Không giới hạn', (int) $r['used_all_time'], (int) $r['used_in_period'], (int) $r['discount_in_period']], $d['rows']),
            ],
            'cancellations' => [
                ['Đơn hàng', 'Món bị hủy', 'Số lượng', 'Giá trị (VND)', 'Lý do', 'Người thao tác', 'Thời điểm hủy'],
                array_map(fn (array $r): array => ['#'.$r['order_id'], $r['name'], (int) $r['quantity'], (int) $r['value'], $r['reason'], $r['actor_name'], $r['cancelled_at']], $d['items']),
            ],
            'refunds' => [
                ['Mã hoàn', 'Đơn hàng', 'Phương thức', 'Trạng thái', 'Số tiền hoàn (VND)', 'Điều chỉnh doanh thu (VND)', 'Lý do', 'Người thực hiện', 'Thời điểm'],
                array_map(fn (array $r): array => ['#'.$r['id'], '#'.$r['order_id'], $r['method_label'], $r['status'], (int) $r['amount'], (int) $r['revenue_adjustment'], $r['reason'], $r['actor_name'], $r['created_at']], $d['rows']),
            ],
            'shifts' => [
                ['Ca', 'Két', 'Trạng thái', 'Mở ca bởi', 'Chốt ca bởi', 'Đầu ca (VND)', 'Dự kiến (VND)', 'Thực đếm (VND)', 'Chênh lệch (VND)', 'Ghi chú'],
                array_map(fn (array $r): array => ['#'.$r['id'], $r['register_name'], $r['status'], $r['opened_by_name'], $r['closed_by_name'], (int) $r['opening_cash'], (int) ($r['expected_cash'] ?? 0), (int) ($r['counted_cash'] ?? 0), (int) ($r['difference'] ?? 0), $r['close_note']], $d['rows']),
            ],
            'payment_methods' => [
                ['Phương thức', 'Số GD thu', 'Đã thu (VND)', 'Số GD hoàn', 'Hoàn tiền (VND)', 'Thực thu ròng (VND)'],
                array_map(fn (array $r): array => [$r['label'], (int) $r['payment_count'], (int) $r['collected'], (int) $r['refund_count'], (int) $r['refunded'], (int) $r['net']], $d['rows']),
            ],
            'kitchen' => [
                ['Nhân viên pha chế', 'Số món hoàn thành', 'TG pha TB (giây)', 'Số lần pha lại'],
                array_map(fn (array $r): array => [$r['name'], (int) $r['items_completed'], $r['make_avg_seconds'] !== null ? (int) $r['make_avg_seconds'] : 'Chưa có dữ liệu', (int) $r['remakes']], $d['by_staff']),
            ],
            'tables' => [
                ['Bàn', 'Khu vực', 'Số phiên phục vụ', 'Số khách ghi nhận', 'Tổng phút sử dụng', 'TG phục vụ TB (phút)'],
                array_map(fn (array $r): array => [$r['name'], $r['area'], (int) $r['sessions'], (int) $r['guests'], (int) $r['occupied_minutes'], $r['avg_duration_minutes'] !== null ? (int) $r['avg_duration_minutes'] : 'Chưa có dữ liệu'], $d['by_table']),
            ],
            'reviews' => [
                ['Loại đánh giá', 'Số lượng', 'Điểm trung bình'],
                array_map(fn (array $r): array => [$r['label'], (int) $r['count'], $r['average_label']], $d['by_kind']),
            ],
            default => [['Mục', 'Giá trị'], []],
        };
    }

    private static function colLetter(int $index): string
    {
        $letter = '';
        while ($index >= 0) {
            $letter = chr(65 + ($index % 26)).$letter;
            $index = intdiv($index, 26) - 1;
        }

        return $letter;
    }
}
