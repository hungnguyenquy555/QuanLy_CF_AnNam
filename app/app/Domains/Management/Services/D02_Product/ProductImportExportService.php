<?php

namespace App\Domains\Management\Services\D02_Product;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Product Excel/CSV Import & Export Service (D02.30, D02.31).
 * Guarantees atomic all-or-nothing import rollback on any validation error,
 * and enforces cost/margin exclusion when user lacks inventory.cost_view permission.
 */
final class ProductImportExportService
{
    private const TEMPLATE_HEADERS = [
        'sku',
        'name',
        'category',
        'price',
        'short_description',
        'description',
        'ingredients',
        'allergens',
        'station_code',
        'available',
    ];

    public function __construct(
        private readonly ProductCatalogService $catalogService
    ) {}

    public function templateCsv(): string
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, self::TEMPLATE_HEADERS);
        $firstCategory = DB::table('categories')->orderBy('sort_order')->value('name') ?: 'Cà phê';
        fputcsv($handle, ['CF-SUADA', 'Cà phê sữa đá mẫu', $firstCategory, '35000', 'Đậm vị phin truyền thống', 'Cà phê Robusta pha phin kết hợp sữa đặc.', 'Cà phê Robusta, sữa đặc, đá', 'Sữa bò', '', '1']);
        fputcsv($handle, ['TRA-DAO', 'Trà đào cam sả mẫu', $firstCategory, '45000', 'Thanh mát hương sả', 'Trà đen ủ lạnh cùng đào miếng và sả tươi.', 'Trà đen, đào ngâm, cam vàng, sả', '', '', '0']);
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * Parse uploaded CSV or XLSX file into associative row arrays.
     *
     * @return list<array<string, string>>
     */
    public function parseUploadedFile(UploadedFile $file): array
    {
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->guessExtension() ?: 'csv');
        $path = $file->getRealPath();
        abort_unless($path !== false && is_file($path), 422, 'Không thể đọc tệp tải lên.');

        $rawMatrix = $ext === 'xlsx'
            ? $this->readXlsxMatrix($path)
            : $this->readCsvMatrix($path);

        if ($rawMatrix === []) {
            return [];
        }

        $headerRow = array_map(fn ($v): string => $this->normalizeHeader((string) $v), array_shift($rawMatrix));
        $rows = [];

        foreach ($rawMatrix as $line) {
            $isEmpty = true;
            foreach ($line as $cell) {
                if (trim((string) $cell) !== '') {
                    $isEmpty = false;
                    break;
                }
            }
            if ($isEmpty) {
                continue;
            }

            $assoc = [];
            foreach ($headerRow as $idx => $colName) {
                if ($colName === '') {
                    continue;
                }
                $assoc[$colName] = trim((string) ($line[$idx] ?? ''));
            }
            $rows[] = $assoc;
        }

        return $rows;
    }

    /**
     * D02.30: Validate all parsed rows for preview without writing to DB.
     *
     * @param  array<int, array<string, mixed>>  $rawRows
     * @return array<string, mixed>
     */
    public function previewRows(array $rawRows): array
    {
        $categories = DB::table('categories')->get(['id', 'code', 'name']);
        $catByCode = [];
        $catByName = [];
        foreach ($categories as $cat) {
            if (! empty($cat->code)) {
                $catByCode[mb_strtolower(trim((string) $cat->code))] = $cat;
            }
            $catByName[mb_strtolower(trim((string) $cat->name))] = $cat;
        }

        $existingSkus = DB::table('products')->whereNotNull('sku')->pluck('id', 'sku')->all();
        $stationsExist = DB::table('kitchen_stations')->exists();
        $activeStations = $stationsExist
            ? DB::table('kitchen_stations')->where('active', true)->pluck('code')->map(fn ($c) => mb_strtolower((string) $c))->all()
            : [];

        $seenFileSkus = [];
        $validatedRows = [];
        $validCount = 0;
        $errorCount = 0;

        foreach (array_values($rawRows) as $index => $raw) {
            $rowNum = $index + 2;
            $errors = [];
            if (! is_array($raw)) {
                $raw = [];
            }

            $sku = $this->catalogService->normalizeSku((string) ($raw['sku'] ?? ''));
            $name = trim((string) ($raw['name'] ?? ''));
            $categoryInput = trim((string) ($raw['category'] ?? ''));
            $priceRaw = trim((string) ($raw['price'] ?? ''));
            $stationRaw = trim((string) ($raw['station_code'] ?? ''));
            $availableRaw = trim((string) ($raw['available'] ?? '1'));

            if ($sku === null) {
                $errors[] = 'Thiếu mã SKU.';
            } elseif (isset($seenFileSkus[$sku])) {
                $errors[] = 'Mã SKU bị trùng trong tệp import (dòng '.$seenFileSkus[$sku].').';
            } else {
                $seenFileSkus[$sku] = $rowNum;
            }

            if ($name === '' || mb_strlen($name) > 120) {
                $errors[] = 'Tên sản phẩm bắt buộc và tối đa 120 ký tự.';
            }

            $catKey = mb_strtolower($categoryInput);
            $matchedCategory = $catByCode[$catKey] ?? $catByName[$catKey] ?? null;
            if (! $matchedCategory) {
                $errors[] = 'Danh mục không tồn tại: '.($categoryInput !== '' ? $categoryInput : '(trống)');
            }

            if ($priceRaw === '' || ! preg_match('/^\d+$/', $priceRaw)) {
                $errors[] = 'Giá bán phải là số nguyên VND không âm (không dùng số thập phân).';
                $price = 0;
            } else {
                $price = (int) $priceRaw;
                if ($price > 100000000) {
                    $errors[] = 'Giá bán vượt quá giới hạn cho phép.';
                }
            }

            $stationCode = $stationRaw !== '' ? mb_substr($stationRaw, 0, 30) : null;
            if ($stationCode !== null && $stationsExist && ! in_array(mb_strtolower($stationCode), $activeStations, true)) {
                $errors[] = 'Quầy pha chế không tồn tại: '.$stationCode;
            }

            $available = $this->parseBool($availableRaw);
            if ($available === null) {
                $errors[] = 'Trạng thái bán không hợp lệ (dùng 1/0).';
                $available = false;
            }

            $isValid = $errors === [];
            if ($isValid) {
                $validCount++;
            } else {
                $errorCount++;
            }

            $existingId = $sku !== null ? ($existingSkus[$sku] ?? null) : null;

            $validatedRows[] = [
                'row_number' => $rowNum,
                'action' => $existingId ? 'update' : 'create',
                'existing_product_id' => $existingId ? (int) $existingId : null,
                'sku' => $sku ?? '',
                'name' => $name,
                'category' => $categoryInput,
                'category_id' => $matchedCategory ? (int) $matchedCategory->id : null,
                'category_name' => $matchedCategory ? $matchedCategory->name : $categoryInput,
                'price' => $price,
                'short_description' => trim((string) ($raw['short_description'] ?? '')),
                'description' => trim((string) ($raw['description'] ?? '')),
                'ingredients' => trim((string) ($raw['ingredients'] ?? '')),
                'allergens' => trim((string) ($raw['allergens'] ?? '')),
                'station_code' => $stationCode,
                'available' => $available,
                'valid' => $isValid,
                'errors' => $errors,
            ];
        }

        return [
            'rows' => $validatedRows,
            'total_count' => count($validatedRows),
            'valid_count' => $validCount,
            'error_count' => $errorCount,
            'can_commit' => count($validatedRows) > 0 && $errorCount === 0,
        ];
    }

    /**
     * D02.30: Atomic import commit. Any validation error rolls back the entire transaction (zero partial writes).
     *
     * @param  array<int, array<string, mixed>>  $rawRows
     * @return array<string, mixed>
     */
    public function commitRows(array $rawRows, string $idempotencyKey, ?int $actorId = null): array
    {
        $actorId ??= Auth::guard('web')->id();

        return IdempotencyService::run(
            'd02.import',
            $idempotencyKey,
            ['rows' => $rawRows],
            function () use ($rawRows, $actorId): array {
                $preview = $this->previewRows($rawRows);
                if ($preview['total_count'] === 0) {
                    throw ValidationException::withMessages([
                        'rows' => ['Tệp import không có dòng dữ liệu nào.'],
                    ]);
                }

                if ($preview['error_count'] > 0) {
                    $messages = [];
                    foreach ($preview['rows'] as $row) {
                        if (! $row['valid']) {
                            $messages[] = 'Dòng '.$row['row_number'].': '.implode(' ', $row['errors']);
                        }
                    }

                    throw ValidationException::withMessages(['rows' => $messages]);
                }

                $created = 0;
                $updated = 0;
                $sortMax = (int) DB::table('products')->max('sort_order');

                foreach ($preview['rows'] as $row) {
                    $existing = DB::table('products')->where('sku', $row['sku'])->lockForUpdate()->first();
                    $sanitizedDesc = $this->catalogService->sanitizeDescription($row['description'] ?: null);

                    if ($existing) {
                        $oldPrice = (int) $existing->price;
                        $newPrice = (int) $row['price'];
                        $available = (bool) $row['available'] && $existing->discontinued_at === null;

                        DB::table('products')->where('id', $existing->id)->update([
                            'name' => $row['name'],
                            'category_id' => $row['category_id'],
                            'category' => $row['category_name'],
                            'price' => $newPrice,
                            'short_description' => $row['short_description'] !== '' ? mb_substr($row['short_description'], 0, 255) : null,
                            'description' => $sanitizedDesc,
                            'ingredients' => $row['ingredients'] !== '' ? mb_substr($row['ingredients'], 0, 500) : null,
                            'allergens' => $row['allergens'] !== '' ? mb_substr($row['allergens'], 0, 255) : null,
                            'station_code' => $row['station_code'],
                            'available' => $available,
                            'sold_out_reason' => $available ? null : ($existing->sold_out_reason ?: 'Tạm hết món'),
                            'updated_at' => now(),
                        ]);

                        if ($oldPrice !== $newPrice) {
                            $this->catalogService->recordPriceHistory(
                                (int) $existing->id,
                                null,
                                $oldPrice,
                                $newPrice,
                                'Import cập nhật giá hàng loạt',
                                $actorId
                            );
                        }
                        $updated++;
                    } else {
                        $sortMax++;
                        $available = (bool) $row['available'];
                        DB::table('products')->insert([
                            'sku' => $row['sku'],
                            'name' => $row['name'],
                            'category_id' => $row['category_id'],
                            'category' => $row['category_name'],
                            'price' => (int) $row['price'],
                            'short_description' => $row['short_description'] !== '' ? mb_substr($row['short_description'], 0, 255) : null,
                            'description' => $sanitizedDesc,
                            'ingredients' => $row['ingredients'] !== '' ? mb_substr($row['ingredients'], 0, 500) : null,
                            'allergens' => $row['allergens'] !== '' ? mb_substr($row['allergens'], 0, 255) : null,
                            'station_code' => $row['station_code'],
                            'available' => $available,
                            'sold_out_reason' => $available ? null : 'Bản nháp',
                            'sort_order' => $sortMax,
                            'is_demo' => false,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                        $created++;
                    }
                }

                AuditService::record(
                    'd02.products.imported',
                    'product',
                    0,
                    ['created' => $created, 'updated' => $updated, 'total' => $created + $updated],
                    null,
                    null,
                    null,
                    null,
                    $actorId
                );

                return [
                    'resource_type' => 'product_import',
                    'resource_id' => $created + $updated,
                    'created' => $created,
                    'updated' => $updated,
                ];
            },
            $actorId
        );
    }

    /**
     * D02.31: Export products to UTF-8 BOM CSV (Excel-friendly), excluding cost/margin unless $includeCost = true.
     *
     * @param  array<string, mixed>  $filters
     */
    public function exportCsv(array $filters, bool $includeCost): string
    {
        $rows = $this->buildExportRows($filters, $includeCost);

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * D02.31: Export products to native XLSX using ZipArchive when requested.
     *
     * @param  array<string, mixed>  $filters
     */
    public function exportXlsx(array $filters, bool $includeCost): string
    {
        abort_unless(class_exists(\ZipArchive::class), 500, 'Máy chủ chưa hỗ trợ xuất XLSX.');
        $rows = $this->buildExportRows($filters, $includeCost);

        $tmpFile = tempnam(sys_get_temp_dir(), 'd02_export_');
        $zip = new \ZipArchive();
        $zip->open($tmpFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/contenttypes">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'</Types>');

        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'</Relationships>');

        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'</Relationships>');

        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="SanPham" sheetId="1" r:id="rId1"/></sheets>'
            .'</workbook>');

        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';

        foreach ($rows as $rowIdx => $row) {
            $r = $rowIdx + 1;
            $sheetXml .= '<row r="'.$r.'">';
            foreach ($row as $colIdx => $val) {
                $colRef = $this->colLetter($colIdx).$r;
                $escaped = htmlspecialchars((string) $val, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $sheetXml .= '<c r="'.$colRef.'" t="inlineStr"><is><t>'.$escaped.'</t></is></c>';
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
     * @param  array<string, mixed>  $filters
     * @return list<list<string>>
     */
    private function buildExportRows(array $filters, bool $includeCost): array
    {
        $data = $this->catalogService->listProducts($filters, $includeCost);
        $headers = ['sku', 'name', 'category', 'price', 'status', 'station_code', 'bom_available'];
        if ($includeCost) {
            $headers[] = 'gia_von_uoc_tinh';
            $headers[] = 'bien_loi_nhuan_pct';
        }

        $rows = [$headers];
        foreach ($data['products'] as $product) {
            $pid = (int) $product->id;
            $status = $product->discontinued_at !== null
                ? 'Ngừng kinh doanh'
                : ($product->available ? 'Đang bán' : ($product->sold_out_reason ?: 'Tạm hết'));
            $bom = $data['bomMap'][$pid] ?? ['available' => true, 'has_recipe' => false];

            $line = [
                $this->safeCell((string) ($product->sku ?: 'SP-'.$pid)),
                $this->safeCell((string) $product->name),
                $this->safeCell((string) $product->category),
                (string) (int) $product->price,
                $this->safeCell($status),
                $this->safeCell((string) ($product->station_code ?? '')),
                $bom['has_recipe'] ? ($bom['available'] ? 'Đủ nguyên liệu' : 'Thiếu nguyên liệu') : 'Chưa gắn công thức',
            ];

            if ($includeCost) {
                $cost = $data['costMap'][$pid] ?? null;
                $line[] = ($cost && $cost['estimated_cost'] !== null) ? (string) $cost['estimated_cost'] : 'chưa có dữ liệu';
                $line[] = ($cost && $cost['gross_margin_pct'] !== null) ? (string) $cost['gross_margin_pct'] : 'chưa có dữ liệu';
            }

            $rows[] = $line;
        }

        return $rows;
    }

    /**
     * @return list<list<string>>
     */
    private function readCsvMatrix(string $path): array
    {
        $raw = (string) file_get_contents($path);
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        $firstLine = strtok($raw, "\r\n") ?: '';
        $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $raw);
        rewind($handle);

        $matrix = [];
        while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
            $matrix[] = array_map(fn ($v): string => (string) $v, $row);
        }
        fclose($handle);

        return $matrix;
    }

    /**
     * @return list<list<string>>
     */
    private function readXlsxMatrix(string $path): array
    {
        abort_unless(class_exists(\ZipArchive::class), 422, 'Hệ thống chưa bật ZipArchive để đọc XLSX.');
        $zip = new \ZipArchive();
        abort_if($zip->open($path) !== true, 422, 'Tệp XLSX không hợp lệ hoặc bị hỏng.');

        $sharedStrings = [];
        $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
        if ($sharedXml !== false) {
            $sx = @simplexml_load_string($sharedXml);
            if ($sx !== false) {
                foreach ($sx->si as $si) {
                    if (isset($si->t)) {
                        $sharedStrings[] = (string) $si->t;
                    } else {
                        $text = '';
                        foreach ($si->r as $run) {
                            $text .= (string) $run->t;
                        }
                        $sharedStrings[] = $text;
                    }
                }
            }
        }

        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        abort_if($sheetXml === false, 422, 'Không tìm thấy sheet dữ liệu trong tệp XLSX.');

        $xml = @simplexml_load_string($sheetXml);
        abort_if($xml === false, 422, 'Nội dung XLSX không đúng định dạng XML.');

        $matrix = [];
        if (isset($xml->sheetData->row)) {
            foreach ($xml->sheetData->row as $row) {
                $line = [];
                $nextIdx = 0;
                foreach ($row->c as $cell) {
                    $ref = (string) $cell['r'];
                    $colIdx = $ref !== '' ? $this->colIndexFromRef($ref) : $nextIdx;
                    $nextIdx = $colIdx + 1;
                    $type = (string) $cell['t'];
                    $val = '';
                    if ($type === 's') {
                        $idx = (int) $cell->v;
                        $val = $sharedStrings[$idx] ?? '';
                    } elseif ($type === 'inlineStr') {
                        $val = (string) ($cell->is->t ?? '');
                    } else {
                        $val = (string) ($cell->v ?? '');
                    }
                    $line[$colIdx] = $val;
                }
                if ($line !== []) {
                    $maxIdx = max(array_keys($line));
                    $filled = [];
                    for ($i = 0; $i <= $maxIdx; $i++) {
                        $filled[] = $line[$i] ?? '';
                    }
                    $matrix[] = $filled;
                }
            }
        }

        return $matrix;
    }

    /**
     * Neutralise spreadsheet formula injection (CSV/XLSX) for user-entered text cells.
     */
    private function safeCell(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }

    private function normalizeHeader(string $header): string
    {
        $clean = strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', $header) ?? $header));
        $clean = str_replace([' ', '-'], '_', $clean);

        return match ($clean) {
            'ma_sku', 'ma_san_pham' => 'sku',
            'ten', 'ten_san_pham', 'ten_mon' => 'name',
            'danh_muc' => 'category',
            'gia', 'gia_ban' => 'price',
            'mo_ta_ngan' => 'short_description',
            'mo_ta', 'mo_ta_chi_tiet' => 'description',
            'thanh_phan' => 'ingredients',
            'di_ung' => 'allergens',
            'quay_pha_che' => 'station_code',
            'dang_ban', 'tinh_trang' => 'available',
            default => $clean,
        };
    }

    private function parseBool(string $val): ?bool
    {
        $norm = mb_strtolower(trim($val));
        if (in_array($norm, ['1', 'true', 'yes', 'co', 'có', 'dang ban', 'đang bán'], true)) {
            return true;
        }
        if (in_array($norm, ['0', 'false', 'no', 'khong', 'không', 'tam het', 'tạm hết', 'nhap', 'nháp'], true)) {
            return false;
        }

        return null;
    }

    private function colLetter(int $index): string
    {
        $letter = '';
        while ($index >= 0) {
            $letter = chr(65 + ($index % 26)).$letter;
            $index = intdiv($index, 26) - 1;
        }

        return $letter;
    }

    private function colIndexFromRef(string $ref): int
    {
        $letters = preg_replace('/[^A-Z]/', '', strtoupper($ref)) ?? 'A';
        $idx = 0;
        for ($i = 0; $i < strlen($letters); $i++) {
            $idx = $idx * 26 + (ord($letters[$i]) - 64);
        }

        return max(0, $idx - 1);
    }
}
