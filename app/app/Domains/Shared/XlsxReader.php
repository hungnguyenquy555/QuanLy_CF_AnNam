<?php

namespace App\Domains\Shared;

/**
 * Đọc bảng tính .xlsx thuần PHP (ZipArchive + SimpleXML) dùng chung cho toàn dự án,
 * không cần cài thêm thư viện ngoài vào composer.json.
 */
final class XlsxReader
{
    /**
     * Đọc trang tính đầu tiên (sheet1) trong tệp .xlsx thành ma trận chuỗi theo từng dòng.
     *
     * @return list<list<string>>
     */
    public static function readMatrix(string $path): array
    {
        abort_unless(class_exists(\ZipArchive::class), 422, 'Hệ thống chưa bật ZipArchive để đọc XLSX.');

        $zip = new \ZipArchive();
        abort_if($zip->open($path) !== true, 422, 'Tệp XLSX không hợp lệ hoặc bị hỏng.');

        $sharedStrings = [];
        $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
        if ($sharedXml !== false) {
            $sx = @simplexml_load_string($sharedXml);
            if ($sx !== false && isset($sx->si)) {
                foreach ($sx->si as $si) {
                    if (isset($si->t)) {
                        $sharedStrings[] = (string) $si->t;
                    } else {
                        $text = '';
                        if (isset($si->r)) {
                            foreach ($si->r as $run) {
                                $text .= (string) ($run->t ?? '');
                            }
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
                    $colIdx = $ref !== '' ? self::colIndexFromRef($ref) : $nextIdx;
                    $nextIdx = $colIdx + 1;
                    $type = (string) $cell['t'];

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

    public static function colIndexFromRef(string $ref): int
    {
        $letters = preg_replace('/[^A-Z]/', '', strtoupper($ref)) ?? 'A';
        $idx = 0;
        for ($i = 0; $i < strlen($letters); $i++) {
            $idx = $idx * 26 + (ord($letters[$i]) - 64);
        }

        return max(0, $idx - 1);
    }
}
