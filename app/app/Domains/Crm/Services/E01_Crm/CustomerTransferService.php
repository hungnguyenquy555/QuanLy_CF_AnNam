<?php

namespace App\Domains\Crm\Services\E01_Crm;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\MoneyService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

/**
 * E01.22 — Nhập danh sách khách từ file Excel lưu dạng CSV (validate + xem trước; KHÔNG mặc định đồng ý quảng cáo).
 * E01.23 — Xuất danh sách khách theo quyền, tối thiểu trường cần thiết, ghi nhật ký.
 */
final class CustomerTransferService
{
    public const MAX_ROWS = 1000;

    /** Tên cột được nhận diện (không dấu, chữ thường) → trường hồ sơ. */
    private const HEADER_MAP = [
        'name' => 'name', 'ho ten' => 'name', 'ho va ten' => 'name', 'ten' => 'name', 'ten khach' => 'name',
        'phone' => 'phone', 'sdt' => 'phone', 'so dien thoai' => 'phone', 'dien thoai' => 'phone',
        'email' => 'email', 'thu dien tu' => 'email',
        'birthday' => 'birthday', 'ngay sinh' => 'birthday',
        'tags' => 'tags', 'nhan' => 'tags',
    ];

    /** Cột đồng ý quảng cáo trong file bị bỏ qua: đồng ý phải ghi nhận riêng theo E01.21. */
    private const CONSENT_HEADERS = ['marketing email', 'marketing sms', 'marketing', 'dong y', 'dong y email', 'dong y sms', 'consent'];

    public function __construct(
        private readonly CustomerProfileService $profiles,
        private readonly CustomerDirectoryService $directory,
    ) {}

    /**
     * @return array{rows: list<array<string, mixed>>, summary: array<string, int>, warnings: list<string>}
     */
    public function preview(string $content, bool $keepBirthdays): array
    {
        $lines = $this->parse($content);
        $warnings = [];
        if ($lines === []) {
            abort(422, 'File không có dữ liệu.');
        }
        $header = array_shift($lines);
        $map = [];
        foreach ($header as $index => $title) {
            $key = $this->normalizeHeader((string) $title);
            if (isset(self::HEADER_MAP[$key])) {
                $map[$index] = self::HEADER_MAP[$key];
            } elseif (in_array($key, self::CONSENT_HEADERS, true) || str_contains($key, 'dong y')) {
                $warnings[] = 'Cột "'.$title.'" (đồng ý quảng cáo) bị bỏ qua: khách nhập từ file mặc định KHÔNG đồng ý nhận quảng cáo.';
            }
        }
        abort_unless(in_array('name', $map, true) && in_array('email', $map, true), 422, 'File cần có ít nhất cột "Họ tên" và "Email".');
        abort_if(count($lines) > self::MAX_ROWS, 422, 'Mỗi lần nhập tối đa '.self::MAX_ROWS.' dòng.');
        if (! $keepBirthdays && in_array('birthday', $map, true)) {
            $warnings[] = 'Ngày sinh không được nhập vì chưa xác nhận mục đích thu thập (E01.06).';
        }

        $existingEmails = DB::table('customers')->pluck('email')->map(fn ($e): string => mb_strtolower((string) $e))->flip()->all();
        $existingPhones = DB::table('customers')->whereNull('merged_into_id')->whereNotNull('phone')->pluck('code', 'phone')->all();
        $seenEmails = [];
        $seenPhones = [];
        $rows = [];
        foreach ($lines as $offset => $cells) {
            if (count(array_filter($cells, fn ($c): bool => trim((string) $c) !== '')) === 0) {
                continue;
            }
            $raw = [];
            foreach ($map as $index => $field) {
                $raw[$field] = trim((string) ($cells[$index] ?? ''));
            }
            $errors = [];
            $status = 'ok';
            $name = $raw['name'] ?? '';
            if ($name === '' || mb_strlen($name) > 80) {
                $errors[] = 'Họ tên bắt buộc, tối đa 80 ký tự.';
            }
            $email = CustomerContact::normalizeEmail($raw['email'] ?? '');
            if ($email === null || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $errors[] = 'Email không hợp lệ.';
            } elseif (isset($existingEmails[$email])) {
                $errors[] = 'Email đã có hồ sơ khách hàng.';
                $status = 'duplicate';
            } elseif (isset($seenEmails[$email])) {
                $errors[] = 'Email lặp lại trong file.';
            }
            $phone = null;
            if (($raw['phone'] ?? '') !== '') {
                $phone = CustomerContact::normalizePhone($raw['phone']);
                if ($phone === null) {
                    $errors[] = 'Số điện thoại không hợp lệ.';
                } elseif (isset($existingPhones[$phone])) {
                    $errors[] = 'Số điện thoại đã có hồ sơ '.$existingPhones[$phone].' (hãy hợp nhất thay vì nhập trùng).';
                    $status = 'duplicate';
                } elseif (isset($seenPhones[$phone])) {
                    $errors[] = 'Số điện thoại lặp lại trong file.';
                }
            }
            $birthday = null;
            if ($keepBirthdays && ($raw['birthday'] ?? '') !== '') {
                $birthday = $this->parseDate($raw['birthday']);
                if ($birthday === null) {
                    $errors[] = 'Ngày sinh không hợp lệ (YYYY-MM-DD hoặc DD/MM/YYYY, trước hôm nay).';
                }
            }
            $tags = array_values(array_filter(array_map('trim', preg_split('/[|;]/', $raw['tags'] ?? '') ?: [])));
            foreach ($tags as $tag) {
                foreach (CustomerProfileService::SENSITIVE_TAG_WORDS as $word) {
                    if (str_contains(mb_strtolower($tag), $word)) {
                        $errors[] = 'Nhãn "'.$tag.'" chứa thông tin nhạy cảm.';
                        break;
                    }
                }
            }
            if ($errors !== [] && $status === 'ok') {
                $status = 'error';
            }
            if ($email !== null) {
                $seenEmails[$email] = true;
            }
            if ($phone !== null) {
                $seenPhones[$phone] = true;
            }
            $rows[] = [
                'line' => $offset + 2,
                'name' => $name,
                'email' => $email,
                'phone' => $phone,
                'birthday' => $birthday,
                'tags' => array_slice(array_map('mb_strtolower', $tags), 0, CustomerProfileService::MAX_TAGS),
                'status' => $status,
                'errors' => $errors,
            ];
        }

        $summary = ['total' => count($rows), 'ok' => 0, 'error' => 0, 'duplicate' => 0];
        foreach ($rows as $row) {
            $summary[$row['status']]++;
        }

        return ['rows' => $rows, 'summary' => $summary, 'warnings' => $warnings];
    }

    /**
     * Nhập các dòng hợp lệ (dòng lỗi / trùng bị bỏ qua). Chạy một lần cho mỗi khóa chống trùng lặp.
     *
     * @return array<string, mixed>
     */
    public function import(string $content, bool $keepBirthdays, string $requestKey): array
    {
        $payload = ['file_sha256' => hash('sha256', $content), 'keep_birthdays' => $keepBirthdays];

        return IdempotencyService::run('e01.customer.import', $requestKey, $payload, function () use ($content, $keepBirthdays): array {
            $preview = $this->preview($content, $keepBirthdays);
            $created = [];
            foreach ($preview['rows'] as $row) {
                if ($row['status'] !== 'ok') {
                    continue;
                }
                $id = (int) DB::table('customers')->insertGetId([
                    'name' => $row['name'],
                    'email' => $row['email'],
                    'phone' => $row['phone'],
                    'birthday' => $row['birthday'],
                    'tags' => $row['tags'] !== [] ? json_encode($row['tags'], JSON_UNESCAPED_UNICODE) : null,
                    'password' => Hash::make(Str::random(48)),
                    // E01.22: không bao giờ mặc định đồng ý quảng cáo khi nhập file.
                    'marketing_email' => false,
                    'marketing_sms' => false,
                    'marketing_consent_at' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $this->profiles->assignCode($id);
                $created[] = $id;
            }
            AuditService::record('e01.customer.imported', 'customer', $created[0] ?? 0, [
                'created' => count($created),
                'skipped' => $preview['summary']['total'] - count($created),
                'summary' => $preview['summary'],
            ]);

            return ['resource_type' => 'customer_import', 'created' => count($created), 'summary' => $preview['summary'], 'status_code' => 201];
        });
    }

    /**
     * E01.23 — Dữ liệu xuất: mặc định KHÔNG có liên hệ; chỉ người có quyền sửa hồ sơ mới xuất kèm SĐT/email.
     *
     * @param  array<string, mixed>  $filters
     * @return array{headers: list<string>, rows: list<list<string>>, filename: string, count: int}
     */
    public function exportData(array $filters, bool $includeContact): array
    {
        $rows = $this->directory->search($filters, $includeContact);
        $headers = ['Mã khách', 'Họ tên', 'Hạng', 'Phân loại', 'Số đơn hợp lệ', 'Chi tiêu thuần (VND)', 'Mua gần nhất', 'Đồng ý email', 'Đồng ý SMS'];
        if ($includeContact) {
            array_splice($headers, 2, 0, ['Số điện thoại', 'Email']);
        }
        $out = [];
        foreach ($rows as $row) {
            $line = [
                $row['code'], $row['name'], $row['tier_label'], implode(', ', $row['class_labels']),
                (string) $row['orders_count'], (string) $row['net_spend'], (string) ($row['last_at'] ?? ''),
                $row['marketing_email'] ? 'Có' : 'Không', $row['marketing_sms'] ? 'Có' : 'Không',
            ];
            if ($includeContact) {
                array_splice($line, 2, 0, [$row['phone'], $row['email']]);
            }
            $out[] = array_map(fn (string $cell): string => self::escapeCsvCell($cell), $line);
        }
        AuditService::record('e01.customer.exported', 'customer', 0, [
            'count' => count($out),
            'fields' => $headers,
            'include_contact' => $includeContact,
            'filters' => array_filter($filters, fn ($v): bool => $v !== null && $v !== ''),
        ]);

        return ['headers' => $headers, 'rows' => $out, 'filename' => 'khach-hang-'.now()->format('Ymd-His').'.csv', 'count' => count($out)];
    }

    public static function escapeCsvCell(string $cell): string
    {
        if (preg_match('/^-?\d+$/', $cell) === 1) {
            return $cell;
        }
        if ($cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$cell;
        }

        return $cell;
    }

    public static function formatVnd(int $amount): string
    {
        return MoneyService::formatVnd($amount);
    }

    /**
     * @return list<list<string>>
     */
    private function parse(string $content): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        if (! mb_check_encoding($content, 'UTF-8')) {
            abort(422, 'File phải lưu dạng CSV UTF-8 (trong Excel: Lưu thành → CSV UTF-8).');
        }
        $firstLine = strtok($content, "\n") ?: '';
        $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return [];
        }
        fwrite($handle, $content);
        rewind($handle);
        $lines = [];
        while (($cells = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            $lines[] = array_map(fn ($c): string => (string) $c, $cells);
        }
        fclose($handle);

        return $lines;
    }

    private function normalizeHeader(string $title): string
    {
        $ascii = Str::ascii(mb_strtolower(trim($title)));

        return trim(preg_replace('/[^a-z0-9]+/', ' ', $ascii) ?? '');
    }

    private function parseDate(string $value): ?string
    {
        foreach (['Y-m-d', 'd/m/Y'] as $format) {
            try {
                $date = CarbonImmutable::createFromFormat('!'.$format, $value);
            } catch (Throwable) {
                continue;
            }
            if ($date !== null && $date->format($format) === $value && $date->lt(CarbonImmutable::today())) {
                return $date->toDateString();
            }
        }

        return null;
    }
}
