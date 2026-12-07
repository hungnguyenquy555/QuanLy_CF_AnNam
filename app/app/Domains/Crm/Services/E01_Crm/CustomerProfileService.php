<?php

namespace App\Domains\Crm\Services\E01_Crm;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\DocumentSequenceService;
use App\Domains\Shared\IdempotencyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * E01.01..E01.06, E01.16, E01.18, E01.21 — Hồ sơ khách hàng tối thiểu, mã khách, liên hệ, ngày sinh, nhãn, ghi chú,
 * và sự đồng ý nhận quảng cáo. Ghi CÙNG bảng `customers` với tài khoản website (A08), không tạo kho song song.
 */
final class CustomerProfileService
{
    public const CODE_PREFIX = 'KH';

    public const MAX_TAGS = 10;

    /** Từ khóa nhạy cảm không được dùng làm nhãn khách hàng (E01.16). */
    public const SENSITIVE_TAG_WORDS = [
        'bệnh', 'benh', 'hiv', 'ung thư', 'mang thai', 'có bầu', 'tôn giáo', 'ton giao', 'đạo', 'chính trị', 'chinh tri',
        'đảng', 'dân tộc', 'dan toc', 'giới tính', 'gioi tinh', 'đồng tính', 'lgbt', 'cccd', 'cmnd', 'hộ chiếu', 'nợ xấu',
        'tiền án', 'tien an', 'khuyết tật', 'thu nhập', 'lương',
    ];

    public const CONSENT_CHANNELS = ['email' => 'Email', 'sms' => 'SMS'];

    public const CONSENT_SOURCES = [
        'counter' => 'Tại quầy (khách đồng ý trực tiếp)',
        'phone' => 'Qua điện thoại',
        'paper_form' => 'Phiếu đăng ký giấy',
        'website' => 'Website / tài khoản khách',
    ];

    public const NOTE_KINDS = ['note' => 'Ghi chú phục vụ', 'call' => 'Cuộc gọi', 'message' => 'Tin nhắn', 'complaint' => 'Khiếu nại', 'visit' => 'Lượt ghé quán'];

    public function __construct(private readonly CustomerDirectoryService $directory) {}

    public function find(int $id): object
    {
        $customer = DB::table('customers')->find($id);
        abort_unless($customer, 404, 'Không tìm thấy khách hàng.');

        return $customer;
    }

    /**
     * E01.01, E01.03..E01.06 — Tạo hồ sơ tối thiểu, cấp mã, kiểm tra trùng điện thoại / email.
     * Trùng số điện thoại → 409 kèm hồ sơ đang có, trừ khi người dùng xác nhận tạo (sẽ hợp nhất sau, E01.20).
     *
     * @param  array{name: string, phone?: string|null, email: string, birthday?: string|null, allow_duplicate?: bool|null}  $data
     * @return array<string, mixed>
     */
    public function create(array $data, string $requestKey): array
    {
        $phone = $this->validPhone($data['phone'] ?? null);
        $email = CustomerContact::normalizeEmail($data['email']);
        $payload = [
            'name' => trim($data['name']), 'phone' => $phone, 'email' => $email, 'birthday' => $data['birthday'] ?? null,
            'allow_duplicate' => ! empty($data['allow_duplicate']),
        ];

        return IdempotencyService::run('e01.customer.create', $requestKey, $payload, function () use ($payload): array {
            abort_if(DB::table('customers')->whereRaw('LOWER(email) = ?', [$payload['email']])->exists(), 422, 'Email này đã thuộc một hồ sơ khách hàng khác.');
            if ($payload['phone'] !== null && ! $payload['allow_duplicate']) {
                $existing = $this->phoneDuplicate($payload['phone']);
                if ($existing) {
                    abort(response()->json([
                        'message' => 'Số điện thoại đã có hồ sơ '.$existing->code.' ('.$existing->name.'). Kiểm tra lại hoặc xác nhận tạo rồi hợp nhất hồ sơ trùng.',
                        'duplicate' => ['id' => (int) $existing->id, 'code' => $existing->code, 'name' => $existing->name],
                    ], 409));
                }
            }

            $id = (int) DB::table('customers')->insertGetId([
                'name' => $payload['name'],
                'email' => $payload['email'],
                'phone' => $payload['phone'],
                'birthday' => $payload['birthday'],
                // Hồ sơ do nhân viên tạo chưa có mật khẩu dùng được; khách tự đặt qua "Quên mật khẩu" (A08).
                'password' => Hash::make(Str::random(48)),
                'marketing_email' => false,
                'marketing_sms' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $code = $this->assignCode($id);
            AuditService::record('e01.customer.created', 'customer', $id, [
                'code' => $code,
                'phone' => CustomerContact::maskPhone($payload['phone']),
                'email' => CustomerContact::maskEmail($payload['email']),
                'birthday_collected' => $payload['birthday'] !== null,
                'duplicate_phone_confirmed' => $payload['allow_duplicate'],
            ]);

            return ['resource_type' => 'customer', 'resource_id' => $id, 'code' => $code, 'status_code' => 201];
        });
    }

    /**
     * E01.02 — Sửa trường được phép, audit thay đổi (liên hệ được che trong nhật ký).
     *
     * @param  array{name?: string, phone?: string|null, email?: string, birthday?: string|null}  $data
     */
    public function update(int $id, array $data): object
    {
        return DB::transaction(function () use ($id, $data): object {
            $customer = DB::table('customers')->where('id', $id)->lockForUpdate()->first();
            abort_unless($customer, 404, 'Không tìm thấy khách hàng.');
            abort_if($customer->merged_into_id !== null, 409, 'Hồ sơ đã được hợp nhất, hãy sửa hồ sơ chính.');

            $changes = [];
            if (array_key_exists('name', $data)) {
                $changes['name'] = trim((string) $data['name']);
            }
            if (array_key_exists('phone', $data)) {
                $changes['phone'] = $this->validPhone($data['phone']);
            }
            if (array_key_exists('email', $data)) {
                $email = CustomerContact::normalizeEmail($data['email']);
                abort_if($email === null, 422, 'Email không được để trống.');
                abort_if(DB::table('customers')->whereRaw('LOWER(email) = ?', [$email])->where('id', '!=', $id)->exists(), 422, 'Email này đã thuộc một hồ sơ khách hàng khác.');
                $changes['email'] = $email;
                if ($email !== mb_strtolower((string) $customer->email)) {
                    // Email mới phải xác minh lại qua tài khoản khách (A08).
                    $changes['email_verified_at'] = null;
                }
            }
            if (array_key_exists('birthday', $data)) {
                $changes['birthday'] = $data['birthday'] ?: null;
            }

            $diff = AuditService::diff($customer, $changes);
            if ($diff === []) {
                return $customer;
            }
            DB::table('customers')->where('id', $id)->update($changes + ['updated_at' => now()]);
            foreach (['phone' => 'maskPhone', 'email' => 'maskEmail'] as $field => $mask) {
                if (isset($diff[$field])) {
                    $diff[$field] = ['from' => CustomerContact::$mask($diff[$field]['from']), 'to' => CustomerContact::$mask($diff[$field]['to'])];
                }
            }
            AuditService::record('e01.customer.updated', 'customer', $id, ['changes' => $diff]);

            return DB::table('customers')->find($id);
        });
    }

    /**
     * E01.03 — Mã khách duy nhất, cấp một lần, không đổi (kể cả sau hợp nhất).
     */
    public function assignCode(int $id): string
    {
        $current = DB::table('customers')->where('id', $id)->value('code');
        if ($current !== null && $current !== '') {
            return (string) $current;
        }
        do {
            $code = DocumentSequenceService::next(self::CODE_PREFIX, null, 'global', 6);
        } while (DB::table('customers')->where('code', $code)->exists());
        DB::table('customers')->where('id', $id)->whereNull('code')->update(['code' => $code, 'updated_at' => now()]);

        return (string) DB::table('customers')->where('id', $id)->value('code');
    }

    /**
     * E01.03 — Cấp mã cho hồ sơ cũ (tài khoản website) chưa có mã.
     */
    public function assignMissingCodes(): int
    {
        $ids = DB::table('customers')->whereNull('code')->orderBy('id')->pluck('id');
        foreach ($ids as $id) {
            $this->assignCode((int) $id);
        }
        if ($ids->isNotEmpty()) {
            AuditService::record('e01.customer.codes_assigned', 'customer', (int) $ids->first(), ['count' => $ids->count()]);
        }

        return $ids->count();
    }

    /**
     * E01.16 — Gắn nhãn nghiệp vụ, chặn nhãn chứa thông tin nhạy cảm.
     *
     * @param  list<string>  $tags
     * @return list<string>
     */
    public function setTags(int $id, array $tags): array
    {
        $customer = $this->find($id);
        $clean = [];
        foreach ($tags as $tag) {
            $value = mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $tag) ?? ''));
            if ($value === '') {
                continue;
            }
            abort_if(mb_strlen($value) > 30, 422, 'Mỗi nhãn tối đa 30 ký tự.');
            abort_if(preg_match('/\d{6,}|@/u', $value) === 1, 422, 'Nhãn không được chứa số điện thoại, email hay số giấy tờ.');
            foreach (self::SENSITIVE_TAG_WORDS as $word) {
                abort_if(str_contains($value, $word), 422, 'Nhãn "'.$value.'" chứa thông tin nhạy cảm không cần thiết, vui lòng dùng nhãn nghiệp vụ.');
            }
            $clean[$value] = $value;
        }
        $clean = array_values($clean);
        abort_if(count($clean) > self::MAX_TAGS, 422, 'Mỗi khách tối đa '.self::MAX_TAGS.' nhãn.');

        $before = $this->directory->decodeTags($customer->tags);
        DB::table('customers')->where('id', $id)->update(['tags' => json_encode($clean, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
        AuditService::record('e01.customer.tags_updated', 'customer', $id, [], ['tags' => $before], ['tags' => $clean]);

        return $clean;
    }

    /**
     * E01.18 — Thêm ghi chú phục vụ (lưu ở `crm_interactions` như CRM cũ, có người ghi và thời điểm).
     */
    public function addNote(int $id, string $kind, string $note, int $actorId): int
    {
        $customer = $this->find($id);
        abort_if($customer->merged_into_id !== null, 409, 'Hồ sơ đã được hợp nhất, hãy ghi chú ở hồ sơ chính.');
        $noteId = (int) DB::table('crm_interactions')->insertGetId([
            'customer_id' => $id, 'kind' => $kind, 'note' => trim($note), 'created_by' => $actorId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        AuditService::record('e01.customer.note_added', 'customer', $id, ['interaction_id' => $noteId, 'kind' => $kind]);

        return $noteId;
    }

    /**
     * @return list<object>
     */
    public function notes(int $id): array
    {
        return DB::table('crm_interactions as i')->leftJoin('users as u', 'u.id', '=', 'i.created_by')
            ->where('i.customer_id', $id)->orderByDesc('i.id')->limit(100)
            ->select('i.*', 'u.name as staff_name')->get()->all();
    }

    /**
     * E01.21 — Ghi nhận / thu hồi đồng ý nhận quảng cáo theo kênh, kèm nguồn và phiên bản điều khoản.
     *
     * @param  array{channel: string, action: string, source: string, version: string}  $data
     * @return array{marketing_email: bool, marketing_sms: bool, marketing_consent_at: ?string}
     */
    public function setConsent(int $id, array $data): array
    {
        return DB::transaction(function () use ($id, $data): array {
            $customer = DB::table('customers')->where('id', $id)->lockForUpdate()->first();
            abort_unless($customer, 404, 'Không tìm thấy khách hàng.');
            abort_if($customer->merged_into_id !== null, 409, 'Hồ sơ đã được hợp nhất, hãy cập nhật ở hồ sơ chính.');

            $field = $data['channel'] === 'sms' ? 'marketing_sms' : 'marketing_email';
            $grant = $data['action'] === 'grant';
            $state = [
                'marketing_email' => (bool) $customer->marketing_email,
                'marketing_sms' => (bool) $customer->marketing_sms,
            ];
            $state[$field] = $grant;
            $consentAt = $grant ? now() : (($state['marketing_email'] || $state['marketing_sms']) ? $customer->marketing_consent_at : null);

            DB::table('customers')->where('id', $id)->update([
                $field => $grant,
                'marketing_consent_at' => $consentAt,
                'updated_at' => now(),
            ]);
            AuditService::record(
                $grant ? 'e01.consent.granted' : 'e01.consent.withdrawn',
                'customer',
                $id,
                ['channel' => $data['channel'], 'source' => $data['source'], 'version' => $data['version']],
                [$field => (bool) $customer->$field],
                [$field => $grant],
            );

            return $state + ['marketing_consent_at' => $consentAt !== null ? (string) $consentAt : null];
        });
    }

    /**
     * E01.01 — Hồ sơ đang dùng cùng số điện thoại (đã chuẩn hóa), nếu có.
     */
    public function phoneDuplicate(?string $raw): ?object
    {
        $phone = CustomerContact::normalizePhone($raw);
        if ($phone === null) {
            return null;
        }

        return DB::table('customers')->where('phone', $phone)->whereNull('merged_into_id')->orderBy('id')->first();
    }

    private function validPhone(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        $phone = CustomerContact::normalizePhone($raw);
        abort_if($phone === null, 422, 'Số điện thoại không hợp lệ (cần số di động Việt Nam 10 chữ số).');

        return $phone;
    }
}
