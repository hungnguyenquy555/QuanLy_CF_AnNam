<?php

namespace App\Domains\Crm\Controllers;

use App\Domains\Crm\Services\E01_Crm\CustomerContact;
use App\Domains\Crm\Services\E01_Crm\CustomerDirectoryService;
use App\Domains\Crm\Services\E01_Crm\CustomerGroupService;
use App\Domains\Crm\Services\E01_Crm\CustomerInsightService;
use App\Domains\Crm\Services\E01_Crm\CustomerMergeService;
use App\Domains\Crm\Services\E01_Crm\CustomerProfileService;
use App\Domains\Crm\Services\E01_Crm\CustomerTransferService;
use App\Domains\Shared\DomainController;
use App\Domains\Shared\RbacService;
use App\Domains\System\Services\F01_Auth\LoginAttemptService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * E01 — Quản lý khách hàng (CRM), E01.01..E01.23.
 *
 * Quyền (mã có sẵn trong F02 PermissionCatalog, không mở rộng mặc định của vai trò nào):
 * crm.lookup (thu ngân: tra cứu chính xác tại quầy), crm.view (xem danh sách/hồ sơ, liên hệ bị che),
 * crm.edit (tạo/sửa, nhãn, nhóm, ghi chú, đồng ý, nhập file, mở khóa đăng nhập, xem liên hệ đầy đủ), crm.merge (hợp nhất), crm.export (xuất).
 */
class E01_CrmController extends DomainController
{
    private const MESSAGES = [
        'name.required' => 'Vui lòng nhập họ tên khách hàng.',
        'name.max' => 'Họ tên tối đa 80 ký tự.',
        'email.required' => 'Vui lòng nhập email của khách.',
        'email.email' => 'Email không hợp lệ.',
        'email.max' => 'Email tối đa 160 ký tự.',
        'phone.max' => 'Số điện thoại quá dài.',
        'birthday.date_format' => 'Ngày sinh phải theo định dạng YYYY-MM-DD.',
        'birthday.before' => 'Ngày sinh phải trước hôm nay.',
        'birthday_purpose.required_with' => 'Chỉ thu ngày sinh khi khách đồng ý mục đích (ưu đãi sinh nhật). Hãy đánh dấu xác nhận mục đích.',
        'birthday_purpose.in' => 'Cần xác nhận mục đích thu ngày sinh.',
        'request_key.required' => 'Thiếu khóa chống trùng lặp.',
        'request_key.max' => 'Khóa chống trùng lặp không hợp lệ.',
        'q.required' => 'Nhập số điện thoại, email đã xác minh hoặc mã khách để tra cứu.',
        'q.max' => 'Nội dung tra cứu quá dài.',
        'tags.array' => 'Danh sách nhãn không hợp lệ.',
        'kind.required' => 'Vui lòng chọn loại.',
        'kind.in' => 'Loại không hợp lệ.',
        'note.required' => 'Vui lòng nhập nội dung ghi chú.',
        'note.max' => 'Ghi chú tối đa 1000 ký tự.',
        'channel.required' => 'Vui lòng chọn kênh nhận quảng cáo.',
        'channel.in' => 'Kênh không hợp lệ.',
        'action.required' => 'Vui lòng chọn ghi nhận hoặc thu hồi.',
        'action.in' => 'Thao tác không hợp lệ.',
        'source.required' => 'Vui lòng chọn nguồn ghi nhận đồng ý.',
        'source.in' => 'Nguồn ghi nhận không hợp lệ.',
        'version.required' => 'Vui lòng nhập phiên bản điều khoản/chính sách khách đã đồng ý.',
        'version.max' => 'Phiên bản tối đa 30 ký tự.',
        'customer_ids.*.exists' => 'Có khách hàng không tồn tại.',
        'primary_id.required' => 'Vui lòng chọn hồ sơ chính.',
        'secondary_id.required' => 'Vui lòng chọn hồ sơ phụ.',
        'primary_id.exists' => 'Hồ sơ chính không tồn tại.',
        'secondary_id.exists' => 'Hồ sơ phụ không tồn tại.',
        'reason.required' => 'Vui lòng nhập lý do hợp nhất.',
        'reason.max' => 'Lý do tối đa 255 ký tự.',
        'file.required' => 'Vui lòng chọn file CSV.',
        'file.file' => 'File tải lên không hợp lệ.',
        'file.max' => 'File tối đa 1 MB.',
        'file.mimes' => 'Chỉ nhận file CSV (Excel: Lưu thành → CSV UTF-8).',
        'from.date_format' => 'Ngày bắt đầu phải theo định dạng YYYY-MM-DD.',
        'to.date_format' => 'Ngày kết thúc phải theo định dạng YYYY-MM-DD.',
        'to.after_or_equal' => 'Ngày kết thúc phải lớn hơn hoặc bằng ngày bắt đầu.',
        'rules.class.in' => 'Phân loại không hợp lệ.',
        'rules.consent.in' => 'Kênh đồng ý không hợp lệ.',
    ];

    public function __construct(
        private readonly CustomerDirectoryService $directory,
        private readonly CustomerProfileService $profiles,
        private readonly CustomerInsightService $insights,
        private readonly CustomerGroupService $groups,
        private readonly CustomerMergeService $merges,
        private readonly CustomerTransferService $transfers,
    ) {}

    /**
     * E01.12..E01.15, E01.19: Danh sách, tìm kiếm, lọc và phân loại khách hàng.
     */
    public function index(Request $request): View|JsonResponse
    {
        $this->requireAnyPermission(['crm.view', 'crm.lookup']);
        if (! RbacService::allowed('crm.view')) {
            // Thu ngân chỉ được tra cứu chính xác, không duyệt danh sách.
            return view('crm.e01.lookup', ['result' => null, 'q' => '']);
        }
        $filters = $this->listFilters($request);
        $fullContact = CustomerContact::canSeeFullContact();
        $rows = $this->directory->search($filters, $fullContact);

        if ($request->expectsJson()) {
            return response()->json(['data' => $rows, 'filters' => $filters]);
        }

        return view('crm.e01.index', [
            'rows' => $rows,
            'filters' => $filters,
            'classes' => CustomerInsightService::CLASSES,
            'tiers' => $this->directory->tierOptions(),
            'groups' => $this->groups->all(),
            'fullContact' => $fullContact,
            'canEdit' => RbacService::allowed('crm.edit'),
            'canMerge' => RbacService::allowed('crm.merge'),
            'canExport' => RbacService::allowed('crm.export'),
            'missingCodes' => DB::table('customers')->whereNull('code')->count(),
        ]);
    }

    /**
     * E01.04, E01.05, E01.19: Tra cứu tại quầy theo liên hệ chính xác (liên hệ luôn được che).
     */
    public function lookup(Request $request): View|JsonResponse
    {
        $this->requireAnyPermission(['crm.view', 'crm.lookup']);
        $data = $request->validate(['q' => [$request->expectsJson() ? 'required' : 'nullable', 'string', 'max:160']], self::MESSAGES);
        if (trim((string) ($data['q'] ?? '')) === '') {
            return view('crm.e01.lookup', ['result' => null, 'q' => '']);
        }
        $result = $this->directory->lookup((string) $data['q']);

        if ($request->expectsJson()) {
            return $result === null
                ? response()->json(['message' => 'Không tìm thấy khách hàng khớp chính xác.', 'data' => null], 404)
                : response()->json(['data' => $result]);
        }

        return view('crm.e01.lookup', ['result' => $result, 'q' => (string) $data['q'], 'searched' => true]);
    }

    /**
     * E01.01, E01.03..E01.06: Tạo hồ sơ tối thiểu, cấp mã, kiểm tra trùng.
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $this->requirePermission('crm.edit');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'phone' => ['nullable', 'string', 'max:25'],
            'email' => ['required', 'email', 'max:160'],
            'birthday' => ['nullable', 'date_format:Y-m-d', 'before:today'],
            'birthday_purpose' => ['nullable', 'required_with:birthday', 'in:1,true,on,yes'],
            'allow_duplicate' => ['nullable', 'boolean'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::MESSAGES);

        if (! $request->expectsJson() && empty($data['allow_duplicate']) && ($duplicate = $this->profiles->phoneDuplicate($data['phone'] ?? null))) {
            return back()->withInput()->withErrors([
                'phone' => 'Số điện thoại đã có hồ sơ '.$duplicate->code.' ('.$duplicate->name.'). Kiểm tra lại, hoặc đánh dấu "Vẫn tạo" rồi hợp nhất hồ sơ trùng.',
            ]);
        }

        $result = $this->profiles->create($data, (string) $data['request_key']);
        $message = 'Đã tạo khách hàng '.$result['code'].'.';
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $result], $result['_replayed'] ? 200 : 201);
        }

        return redirect()->route('e01.customers.show', $result['resource_id'])->with('success', $message);
    }

    /**
     * E01.07..E01.11, E01.18: Hồ sơ khách, lịch sử mua, chỉ số, món yêu thích, ghi chú.
     */
    public function show(Request $request, int $id, LoginAttemptService $attempts): View|JsonResponse
    {
        $this->requirePermission('crm.view');
        $period = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ], self::MESSAGES);
        $customer = $this->profiles->find($id);
        $fullContact = CustomerContact::canSeeFullContact();
        $loyalty = DB::table('customer_loyalty')->where('customer_id', $id)->first();
        $row = $this->directory->rows([(object) ((array) $customer + ['points' => $loyalty->points ?? null, 'tier' => $loyalty->tier ?? null])], $fullContact)[0];

        $from = ! empty($period['from']) ? CarbonImmutable::parse($period['from'])->startOfDay() : null;
        $to = ! empty($period['to']) ? CarbonImmutable::parse($period['to'])->endOfDay() : null;
        $periodStats = ($from || $to) ? $this->insights->statsFor([$id], $from, $to)[$id] : null;

        $data = [
            'customer' => $row,
            'raw' => $customer,
            'birthday' => $customer->birthday,
            'emailVerified' => ! empty($customer->email_verified_at),
            'consentAt' => $customer->marketing_consent_at,
            'loyalty' => $loyalty,
            'pointHistory' => DB::table('loyalty_transactions')->where('customer_id', $id)->orderByDesc('id')->limit(20)->get(),
            'history' => $this->insights->purchaseHistory($id),
            'favorites' => $this->insights->favorites($id),
            'notes' => $this->profiles->notes($id),
            'legacyNote' => $customer->notes,
            'memberOf' => DB::table('crm_segment_members as m')->join('crm_segments as s', 's.id', '=', 'm.segment_id')
                ->where('m.customer_id', $id)->orderBy('s.name')->get(['s.id', 's.name', 's.kind']),
            'mergedInto' => $customer->merged_into_id ? DB::table('customers')->find($customer->merged_into_id) : null,
            'mergedFrom' => DB::table('customers')->where('merged_into_id', $id)->orderBy('id')->get(['id', 'code', 'name']),
            'period' => ['from' => $period['from'] ?? null, 'to' => $period['to'] ?? null, 'stats' => $periodStats],
        ];

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $row,
                'history' => $data['history'],
                'favorites' => $data['favorites'],
                'notes' => $data['notes'],
                'period' => $data['period'],
                'merged_into_id' => $customer->merged_into_id,
            ]);
        }

        return view('crm.e01.show', $data + [
            'fullContact' => $fullContact,
            'canEdit' => RbacService::allowed('crm.edit'),
            'canMerge' => RbacService::allowed('crm.merge'),
            'lockedUntil' => $attempts->lockedUntil($customer),
            'failedLogins' => (int) ($customer->failed_login_count ?? 0),
            'noteKinds' => CustomerProfileService::NOTE_KINDS,
            'consentSources' => CustomerProfileService::CONSENT_SOURCES,
            'consentChannels' => CustomerProfileService::CONSENT_CHANNELS,
        ]);
    }

    /**
     * E01.02, E01.04..E01.06: Sửa thông tin được phép, audit thay đổi.
     */
    public function update(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requirePermission('crm.edit');
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:80'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:25'],
            'email' => ['sometimes', 'required', 'email', 'max:160'],
            'birthday' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before:today'],
            'birthday_purpose' => ['nullable', 'in:1,true,on,yes'],
        ], self::MESSAGES);
        if (! empty($data['birthday']) && (string) $this->profiles->find($id)->birthday !== $data['birthday']) {
            abort_if(empty($data['birthday_purpose']), 422, self::MESSAGES['birthday_purpose.required_with']);
        }
        unset($data['birthday_purpose']);
        $customer = $this->profiles->update($id, $data);

        return $this->respond($request, 'Đã cập nhật hồ sơ khách hàng.', $id, ['code' => $customer->code]);
    }

    /**
     * Mở khóa đăng nhập website khi khách bị khóa tạm, hoặc xóa các lần nhập sai mật khẩu chưa tới mức khóa (A08).
     */
    public function unlockLogin(Request $request, int $id, LoginAttemptService $attempts): RedirectResponse|JsonResponse
    {
        $this->requirePermission('crm.edit');
        $this->profiles->find($id);
        $unlocked = $attempts->unlockCustomer($id);

        return $this->respond($request, $unlocked ? 'Đã mở khóa đăng nhập website cho khách.' : 'Tài khoản của khách không bị khóa.', $id, ['unlocked' => $unlocked]);
    }

    /**
     * E01.16: Gắn nhãn nghiệp vụ.
     */
    public function tags(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requirePermission('crm.edit');
        $data = $request->validate(['tags' => ['nullable'], 'tags.*' => ['string', 'max:60']], self::MESSAGES);
        $tags = $data['tags'] ?? [];
        if (is_string($tags)) {
            $tags = explode(',', $tags);
        }
        $saved = $this->profiles->setTags($id, array_values(array_map('strval', (array) $tags)));

        return $this->respond($request, 'Đã cập nhật nhãn khách hàng.', $id, ['tags' => $saved]);
    }

    /**
     * E01.18: Thêm ghi chú phục vụ.
     */
    public function addNote(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requirePermission('crm.edit');
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(CustomerProfileService::NOTE_KINDS))],
            'note' => ['required', 'string', 'max:1000'],
        ], self::MESSAGES);
        $noteId = $this->profiles->addNote($id, $data['kind'], $data['note'], (int) Auth::guard('web')->id());

        return $this->respond($request, 'Đã thêm ghi chú.', $id, ['note_id' => $noteId], 201);
    }

    /**
     * E01.21: Ghi nhận / thu hồi đồng ý nhận quảng cáo.
     */
    public function consent(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requirePermission('crm.edit');
        $data = $request->validate([
            'channel' => ['required', Rule::in(array_keys(CustomerProfileService::CONSENT_CHANNELS))],
            'action' => ['required', Rule::in(['grant', 'withdraw'])],
            'source' => ['required', Rule::in(array_keys(CustomerProfileService::CONSENT_SOURCES))],
            'version' => ['required', 'string', 'max:30'],
        ], self::MESSAGES);
        $state = $this->profiles->setConsent($id, $data);
        $message = $data['action'] === 'grant' ? 'Đã ghi nhận đồng ý nhận quảng cáo.' : 'Đã thu hồi đồng ý nhận quảng cáo.';

        return $this->respond($request, $message, $id, $state);
    }

    /**
     * E01.03: Cấp mã cho hồ sơ cũ chưa có mã.
     */
    public function assignCodes(Request $request): RedirectResponse|JsonResponse
    {
        $this->requirePermission('crm.edit');
        $count = $this->profiles->assignMissingCodes();
        $message = $count > 0 ? 'Đã cấp mã cho '.$count.' khách hàng.' : 'Mọi khách hàng đều đã có mã.';
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'count' => $count]);
        }

        return redirect()->route('e01.index')->with('success', $message);
    }

    /**
     * E01.17: Danh sách nhóm khách hàng.
     */
    public function groups(Request $request): View|JsonResponse
    {
        $this->requirePermission('crm.view');
        $groups = $this->groups->all();
        if ($request->expectsJson()) {
            return response()->json(['data' => $groups]);
        }

        return view('crm.e01.groups', [
            'groups' => $groups,
            'kinds' => array_diff_key(CustomerGroupService::KINDS, ['consent' => true]),
            'classes' => CustomerInsightService::CLASSES,
            'tiers' => $this->directory->tierOptions(),
            'canEdit' => RbacService::allowed('crm.edit'),
        ]);
    }

    public function storeGroup(Request $request): RedirectResponse|JsonResponse
    {
        $this->requirePermission('crm.edit');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'kind' => ['required', Rule::in(['manual', 'vip', 'dynamic'])],
            'rules' => ['nullable', 'array'],
            'rules.class' => ['nullable', Rule::in(array_keys(CustomerInsightService::CLASSES))],
            'rules.tier' => ['nullable', 'string', 'max:30'],
            'rules.tag' => ['nullable', 'string', 'max:30'],
            'rules.consent' => ['nullable', Rule::in(['email', 'sms'])],
            'customer_ids' => ['nullable', 'array'],
            'customer_ids.*' => ['integer', 'exists:customers,id'],
        ], self::MESSAGES + ['name.max' => 'Tên nhóm tối đa 120 ký tự.', 'name.required' => 'Vui lòng nhập tên nhóm.']);
        $id = $this->groups->create($data);
        $message = 'Đã tạo nhóm khách hàng "'.$data['name'].'".';
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => ['id' => $id]], 201);
        }

        return redirect()->route('e01.groups.index')->with('success', $message);
    }

    public function addGroupMembers(Request $request, int $groupId): RedirectResponse|JsonResponse
    {
        $this->requirePermission('crm.edit');
        $data = $request->validate([
            'customer_ids' => ['required', 'array'],
            'customer_ids.*' => ['integer', 'exists:customers,id'],
        ], self::MESSAGES + ['customer_ids.required' => 'Vui lòng chọn khách hàng.']);
        $added = $this->groups->addMembers($groupId, array_map('intval', $data['customer_ids']));
        $message = 'Đã thêm '.$added.' khách vào nhóm.';
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'added' => $added]);
        }

        return back()->with('success', $message);
    }

    public function removeGroupMember(Request $request, int $groupId, int $customerId): RedirectResponse|JsonResponse
    {
        $this->requirePermission('crm.edit');
        $this->groups->removeMember($groupId, $customerId);
        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã bỏ khách khỏi nhóm.']);
        }

        return back()->with('success', 'Đã bỏ khách khỏi nhóm.');
    }

    /**
     * E01.20: Phát hiện hồ sơ trùng.
     */
    public function duplicates(Request $request): View|JsonResponse
    {
        $this->requirePermission('crm.merge');
        $duplicates = $this->merges->duplicates();
        if ($request->expectsJson()) {
            return response()->json(['data' => $duplicates]);
        }

        return view('crm.e01.duplicates', ['duplicates' => $duplicates, 'fullContact' => CustomerContact::canSeeFullContact()]);
    }

    /**
     * E01.20: Xem trước hợp nhất.
     */
    public function mergePreview(Request $request): View|JsonResponse
    {
        $this->requirePermission('crm.merge');
        $data = $request->validate([
            'primary_id' => ['required', 'integer', 'exists:customers,id'],
            'secondary_id' => ['required', 'integer', 'exists:customers,id'],
        ], self::MESSAGES);
        $preview = $this->merges->preview((int) $data['primary_id'], (int) $data['secondary_id']);
        if ($request->expectsJson()) {
            return response()->json(['data' => $preview]);
        }

        return view('crm.e01.merge', ['preview' => $preview, 'fullContact' => CustomerContact::canSeeFullContact()]);
    }

    /**
     * E01.20: Hợp nhất hồ sơ phụ vào hồ sơ chính (bảo toàn đơn/điểm, audit, chống trùng lặp).
     */
    public function merge(Request $request): RedirectResponse|JsonResponse
    {
        $this->requirePermission('crm.merge');
        $data = $request->validate([
            'primary_id' => ['required', 'integer', 'exists:customers,id'],
            'secondary_id' => ['required', 'integer', 'exists:customers,id'],
            'reason' => ['required', 'string', 'max:255'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::MESSAGES);
        $result = $this->merges->merge((int) $data['primary_id'], (int) $data['secondary_id'], (string) $data['reason'], (string) $data['request_key']);
        $message = 'Đã hợp nhất hồ sơ trùng vào hồ sơ chính.';
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $result], $result['_replayed'] ? 200 : 201);
        }

        return redirect()->route('e01.customers.show', (int) $data['primary_id'])->with('success', $message);
    }

    /**
     * E01.22: Màn nhập danh sách khách.
     */
    public function importForm(): View
    {
        $this->requirePermission('crm.edit');

        return view('crm.e01.import', ['preview' => null]);
    }

    public function importPreview(Request $request): View|JsonResponse
    {
        $this->requirePermission('crm.edit');
        $data = $request->validate([
            'file' => ['required', 'file', 'max:1024', 'mimes:csv,txt'],
            'birthday_purpose' => ['nullable', 'in:1,true,on,yes'],
        ], self::MESSAGES);
        $content = (string) file_get_contents($request->file('file')->getRealPath());
        $preview = $this->transfers->preview($content, ! empty($data['birthday_purpose']));
        if ($request->expectsJson()) {
            return response()->json(['data' => $preview]);
        }

        return view('crm.e01.import', [
            'preview' => $preview,
            'keepBirthdays' => ! empty($data['birthday_purpose']),
        ]);
    }

    public function importCommit(Request $request): RedirectResponse|JsonResponse
    {
        $this->requirePermission('crm.edit');
        $data = $request->validate([
            'file' => ['required', 'file', 'max:1024', 'mimes:csv,txt'],
            'birthday_purpose' => ['nullable', 'in:1,true,on,yes'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::MESSAGES);
        $content = (string) file_get_contents($request->file('file')->getRealPath());
        $result = $this->transfers->import($content, ! empty($data['birthday_purpose']), (string) $data['request_key']);
        $message = 'Đã nhập '.$result['created'].' khách hàng; bỏ qua '.($result['summary']['total'] - $result['created']).' dòng lỗi/trùng.';
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $result], $result['_replayed'] ? 200 : 201);
        }

        return redirect()->route('e01.index')->with('success', $message);
    }

    /**
     * E01.23: Xuất danh sách khách theo quyền (tối thiểu trường, ghi nhật ký).
     */
    public function export(Request $request): StreamedResponse
    {
        $this->requirePermission('crm.export');
        $filters = $this->listFilters($request);
        $includeContact = $request->boolean('include_contact');
        abort_if($includeContact && ! RbacService::allowed('crm.edit'), 403, 'Bạn không có quyền xuất thông tin liên hệ của khách hàng.');
        $export = $this->transfers->exportData($filters, $includeContact);

        return response()->streamDownload(function () use ($export): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $export['headers'], ',', '"', '');
            foreach ($export['rows'] as $row) {
                fputcsv($out, $row, ',', '"', '');
            }
            fclose($out);
        }, $export['filename'], ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @return array<string, mixed>
     */
    private function listFilters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'tier' => ['nullable', 'string', 'max:30'],
            'class' => ['nullable', Rule::in(array_keys(CustomerInsightService::CLASSES))],
            'tag' => ['nullable', 'string', 'max:30'],
            'group_id' => ['nullable', 'integer', 'exists:crm_segments,id'],
            'include_merged' => ['nullable', 'boolean'],
        ], self::MESSAGES + ['class.in' => 'Phân loại không hợp lệ.', 'group_id.exists' => 'Nhóm khách không tồn tại.']);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function requireAnyPermission(array $permissions): void
    {
        foreach ($permissions as $permission) {
            if (RbacService::allowed($permission)) {
                return;
            }
        }
        abort(403, 'Tài khoản không có quyền truy cập dữ liệu khách hàng.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function respond(Request $request, string $message, int $customerId, array $data = [], int $status = 200): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $data], $status);
        }

        return redirect()->route('e01.customers.show', $customerId)->with('success', $message);
    }
}
