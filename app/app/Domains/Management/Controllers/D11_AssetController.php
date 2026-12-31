<?php

namespace App\Domains\Management\Controllers;

use App\Domains\Management\Services\D11_Asset\AssetService;
use App\Domains\Management\Services\D11_Asset\DepreciationService;
use App\Domains\Management\Services\D11_Asset\DisposalService;
use App\Domains\Management\Services\D11_Asset\MaintenanceService;
use App\Domains\Shared\DomainController;
use App\Domains\Shared\MoneyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * D11 — Quản lý tài sản và thiết bị (D11.01..D11.17).
 * Truy cập: Chủ quán, Kế toán (finance.manage) hoặc vai trò được cấp `assets.manage`.
 * Nguyên giá, chi phí, khấu hao, thanh lý: chỉ Chủ quán và Kế toán.
 */
class D11_AssetController extends DomainController
{
    private const MONEY_RULES = ['integer', 'min:0', 'max:100000000000'];

    private const MESSAGES = [
        'name.required' => 'Vui lòng nhập tên tài sản.',
        'name.max' => 'Tên tài sản tối đa 120 ký tự.',
        'category.required' => 'Vui lòng chọn danh mục tài sản.',
        'category.in' => 'Danh mục tài sản không hợp lệ.',
        'acquired_on.required' => 'Vui lòng nhập ngày mua.',
        'in_service_on.after_or_equal' => 'Ngày đưa vào sử dụng không được trước ngày mua.',
        'warranty_until.after_or_equal' => 'Ngày hết bảo hành không được trước ngày mua.',
        'useful_life_months.*' => 'Thời gian khấu hao phải từ 1 đến 600 tháng.',
        'device_code.unique' => 'Mã thiết bị POS này đã được dùng cho tài sản khác.',
        'device_code.max' => 'Mã thiết bị POS tối đa 60 ký tự.',
        'pos_station.max' => 'Trạm / két POS tối đa 60 ký tự.',
        'document_ref.max' => 'Số chứng từ mua tối đa 60 ký tự.',
        'related_cost.integer' => 'Chi phí liên quan phải là số nguyên VND.',
        'related_cost.min' => 'Chi phí liên quan không được âm.',
        'related_cost.max' => 'Chi phí liên quan vượt giới hạn cho phép.',
        'warranty_supplier_id.exists' => 'Nhà cung cấp bảo hành không tồn tại.',
        'maintenance_interval_days.*' => 'Chu kỳ bảo trì phải từ 1 đến 3.650 ngày.',
        'work_done.max' => 'Nội dung công việc đã làm tối đa 2.000 ký tự.',
        'vendor_name.max' => 'Tên đơn vị sửa / bảo trì tối đa 120 ký tự.',
        'finance_voucher_id.required_if' => 'Vui lòng chọn phiếu chi D08 cần liên kết.',
        'finance_voucher_id.exists' => 'Phiếu chi D08 không tồn tại.',
        'acquired_on.date_format' => 'Ngày mua phải theo định dạng YYYY-MM-DD.',
        'acquired_on.before_or_equal' => 'Ngày mua không được ở tương lai.',
        'quantity.required' => 'Vui lòng nhập số lượng.',
        'quantity.integer' => 'Số lượng phải là số nguyên.',
        'quantity.min' => 'Số lượng tối thiểu là 1.',
        'quantity.max' => 'Số lượng vượt giới hạn cho phép.',
        'cost.required' => 'Vui lòng nhập nguyên giá.',
        'cost.integer' => 'Nguyên giá phải là số nguyên VND.',
        'cost.min' => 'Nguyên giá không được âm.',
        'cost.max' => 'Nguyên giá vượt giới hạn cho phép.',
        'residual_value.integer' => 'Giá trị thu hồi phải là số nguyên VND.',
        'residual_value.min' => 'Giá trị thu hồi không được âm.',
        'residual_value.max' => 'Giá trị thu hồi vượt giới hạn cho phép.',
        'status.required' => 'Vui lòng chọn tình trạng.',
        'status.in' => 'Tình trạng không hợp lệ.',
        'payment.in' => 'Cách ghi nhận thanh toán không hợp lệ.',
        'method.required' => 'Vui lòng chọn phương thức.',
        'method.in' => 'Phương thức không hợp lệ.',
        'note.max' => 'Ghi chú tối đa 255 ký tự.',
        'reason.required' => 'Vui lòng nhập lý do.',
        'reason.max' => 'Lý do tối đa 255 ký tự.',
        'request_key.required' => 'Thiếu khóa chống trùng lặp.',
        'request_key.max' => 'Khóa chống trùng lặp không hợp lệ.',
        'kind.required' => 'Vui lòng chọn loại.',
        'kind.in' => 'Loại không hợp lệ.',
        'scheduled_on.required' => 'Vui lòng chọn ngày.',
        'scheduled_on.date_format' => 'Ngày phải theo định dạng YYYY-MM-DD.',
        'performed_by.exists' => 'Người phụ trách không tồn tại.',
        'completed_on.required' => 'Vui lòng nhập ngày hoàn thành.',
        'completed_on.date_format' => 'Ngày hoàn thành phải theo định dạng YYYY-MM-DD.',
        'next_scheduled_on.date_format' => 'Ngày bảo trì kế tiếp phải theo định dạng YYYY-MM-DD.',
        'disposed_on.required' => 'Vui lòng nhập ngày thanh lý.',
        'disposed_on.date_format' => 'Ngày thanh lý phải theo định dạng YYYY-MM-DD.',
        'proceeds.required' => 'Vui lòng nhập tiền thu thanh lý (0 nếu không thu).',
        'proceeds.integer' => 'Tiền thu thanh lý phải là số nguyên VND.',
        'proceeds.min' => 'Tiền thu thanh lý không được âm.',
        'file.required' => 'Vui lòng chọn tệp chứng từ.',
        'file.file' => 'Tệp chứng từ không hợp lệ.',
        'file.mimes' => 'Chỉ nhận tệp PDF, JPG, PNG hoặc WEBP.',
        'file.max' => 'Tệp chứng từ tối đa 5 MB.',
        'doc_kind.in' => 'Loại chứng từ không hợp lệ.',
        'title.max' => 'Tiêu đề tối đa 160 ký tự.',
        'warning_days.integer' => 'Số ngày cảnh báo phải là số nguyên.',
        'warning_days.min' => 'Số ngày cảnh báo tối thiểu 1.',
        'warning_days.max' => 'Số ngày cảnh báo tối đa 90.',
    ];

    /**
     * Thông tin nhận diện, POS, chứng từ, bảo hành, chu kỳ bảo trì và khấu hao riêng của tài sản.
     *
     * @return array<string, mixed>
     */
    private function detailRules(?int $ignoreAssetId = null, bool $ignoreUnique = false): array
    {
        $deviceCodeRules = ['nullable', 'string', 'max:60'];
        if (! $ignoreUnique) {
            $deviceCodeRules[] = Rule::unique('business_assets', 'device_code')->ignore($ignoreAssetId);
        }

        return [
            'model' => ['nullable', 'string', 'max:80'],
            'serial_number' => ['nullable', 'string', 'max:80'],
            'location' => ['nullable', 'string', 'max:120'],
            'specs' => ['nullable'],
            'device_code' => $deviceCodeRules,
            'pos_station' => ['nullable', 'string', 'max:60'],
            'document_ref' => ['nullable', 'string', 'max:60'],
            'related_cost' => ['nullable', ...self::MONEY_RULES],
            'in_service_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:acquired_on'],
            'warranty_supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'warranty_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:acquired_on'],
            'warranty_terms' => ['nullable', 'string', 'max:255'],
            'maintenance_interval_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'useful_life_months' => ['nullable', 'integer', 'min:1', 'max:600'],
        ];
    }

    public function __construct(
        private readonly AssetService $assets,
        private readonly MaintenanceService $maintenances,
        private readonly DisposalService $disposals,
        private readonly DepreciationService $depreciation,
    ) {}

    /**
     * D11.01, D11.11, D11.13, D11.16: Danh sách tài sản, cảnh báo bảo trì và tổng giá trị.
     */
    public function index(Request $request): View|JsonResponse
    {
        $actor = $this->requireAssetAccess();
        $withCost = AssetService::canSeeCost($actor);
        $filters = $request->validate([
            'group' => ['nullable', Rule::in(array_keys(AssetService::GROUPS))],
            'category' => ['nullable', 'string', 'max:60'],
            'status' => ['nullable', Rule::in(array_keys(AssetService::STATUSES))],
            'q' => ['nullable', 'string', 'max:120'],
            'warning_days' => ['nullable', 'integer', 'min:1', 'max:90'],
        ], self::MESSAGES);

        $assets = $this->assets->list($filters, $withCost);
        $allAssets = $this->assets->list([], $withCost);
        $summary = $this->assets->summary($allAssets, $withCost);
        $warranties = AssetService::endingWarranties($allAssets);
        $alerts = $this->maintenances->alerts(isset($filters['warning_days']) ? (int) $filters['warning_days'] : null);

        if ($request->expectsJson()) {
            return response()->json(['data' => $assets->values(), 'summary' => $summary, 'alerts' => $alerts, 'warranties' => $warranties]);
        }

        return view('admin.d11.index', [
            'warranties' => $warranties,
            'assets' => $assets,
            'summary' => $summary,
            'alerts' => $alerts,
            'filters' => $filters,
            'withCost' => $withCost,
            'categories' => AssetService::CATEGORIES,
            'groups' => AssetService::GROUPS,
            'statuses' => AssetService::STATUSES,
            'manualStatuses' => AssetService::MANUAL_STATUSES,
            'paymentOptions' => AssetService::PAYMENT_OPTIONS,
            'policyMonths' => DepreciationService::POLICY_MONTHS,
            'suppliers' => DB::table('suppliers')->orderBy('name')->get(['id', 'code', 'name']),
        ]);
    }

    /**
     * D11.02, D11.08, D11.09: Thêm tài sản.
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $actor = $this->requireAssetAccess();
        $rawKey = trim((string) $request->input('request_key', ''));
        $isReplayCandidate = $rawKey !== '' && DB::table('idempotency_records')
            ->where('scope', 'd11.asset.create')
            ->where('idempotency_key', $rawKey)
            ->exists();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'category' => ['required', Rule::in(array_keys(AssetService::CATEGORIES))],
            'acquired_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'cost' => ['nullable', ...self::MONEY_RULES],
            'residual_value' => ['nullable', ...self::MONEY_RULES],
            'status' => ['required', Rule::in(AssetService::MANUAL_STATUSES)],
            'payment' => ['nullable', Rule::in(array_keys(AssetService::PAYMENT_OPTIONS))],
            'note' => ['nullable', 'string', 'max:255'],
            ...$this->detailRules(ignoreUnique: $isReplayCandidate),
            'request_key' => ['required', 'string', 'max:100'],
        ], self::MESSAGES);

        $result = $this->assets->create($data, $actor, (string) $data['request_key']);
        $asset = $result['asset'];
        $message = 'Đã thêm tài sản '.$asset->code.' · '.$asset->name.'.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $asset, 'replayed' => $result['replayed']], $result['replayed'] ? 200 : 201);
        }

        return redirect()->route('d11.assets.show', $asset->id)->with('success', $message);
    }

    /**
     * D11.03..D11.17: Hồ sơ tài sản, lịch bảo trì, chứng từ, khấu hao, lịch sử.
     */
    public function show(Request $request, int $id): View|JsonResponse
    {
        $actor = $this->requireAssetAccess();
        $withCost = AssetService::canSeeCost($actor);
        $asset = $this->assets->find($id, $withCost);
        $maintenances = $this->maintenances->forAsset($id, $withCost);
        $documents = $this->assets->documents($id, $withCost);
        $history = $this->assets->history($id, $withCost);
        $vouchers = $withCost ? $this->assets->vouchers($id) : collect();
        $schedule = $withCost ? $this->depreciation->schedule($asset) : [];

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $asset,
                'maintenances' => $maintenances->values(),
                'documents' => $documents->values(),
                'history' => $history,
                'vouchers' => $vouchers->values(),
                'depreciation_schedule' => $schedule,
            ]);
        }

        return view('admin.d11.show', [
            'asset' => $asset,
            'maintenances' => $maintenances,
            'documents' => $documents,
            'history' => $history,
            'vouchers' => $vouchers,
            'schedule' => $schedule,
            'withCost' => $withCost,
            'categories' => AssetService::CATEGORIES,
            'manualStatuses' => AssetService::MANUAL_STATUSES,
            'statuses' => AssetService::STATUSES,
            'docKinds' => AssetService::DOC_KINDS,
            'kinds' => MaintenanceService::KINDS,
            'costMethods' => MaintenanceService::COST_METHODS,
            'staff' => DB::table('users')->where('active', true)->orderBy('name')->get(['id', 'name']),
            'suppliers' => DB::table('suppliers')->orderBy('name')->get(['id', 'code', 'name']),
            'linkableVouchers' => $withCost ? $this->maintenances->linkableVouchers() : collect(),
        ]);
    }

    /**
     * D11.03..D11.06, D11.09: Sửa thông tin nhận diện tài sản (không gồm tiền).
     */
    public function update(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireAssetAccess();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'category' => ['required', Rule::in(array_keys(AssetService::CATEGORIES))],
            'acquired_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'note' => ['nullable', 'string', 'max:255'],
            ...$this->detailRules(ignoreAssetId: $id),
        ], self::MESSAGES);
        $asset = $this->assets->update($id, $data, $actor);

        return $this->respond($request, 'Đã cập nhật thông tin tài sản '.$asset->code.'.', $id, $asset);
    }

    /**
     * D11.08: Điều chỉnh nguyên giá / giá trị thu hồi (chỉ Chủ quán, Kế toán; trước khi ghi phiếu chi).
     */
    public function value(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireAssetAccess();
        $data = $request->validate([
            'cost' => ['required', ...self::MONEY_RULES],
            'residual_value' => ['nullable', ...self::MONEY_RULES],
            'reason' => ['required', 'string', 'max:255'],
        ], self::MESSAGES);
        $asset = $this->assets->updateValue($id, (int) $data['cost'], (int) ($data['residual_value'] ?? 0), (string) $data['reason'], $actor);

        return $this->respond($request, 'Đã điều chỉnh giá trị tài sản '.$asset->code.'.', $id, $asset);
    }

    /**
     * D11.08: Ghi phiếu chi mua tài sản (đúng 1 lần).
     */
    public function purchasePayment(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireAssetAccess();
        $data = $request->validate([
            'method' => ['required', Rule::in(['cash', 'bank'])],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::MESSAGES);
        $result = $this->assets->recordPurchasePayment($id, (string) $data['method'], $actor, (string) $data['request_key']);
        $message = 'Đã ghi phiếu chi mua tài sản '.MoneyService::formatVnd((int) $result['asset']->cost).'.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $result['asset'], 'voucher_id' => $result['voucher_id'], 'replayed' => $result['replayed']], $result['replayed'] ? 200 : 201);
        }

        return redirect()->route('d11.assets.show', $id)->with('success', $message);
    }

    /**
     * D11.11: Đổi tình trạng sử dụng.
     */
    public function status(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireAssetAccess();
        $data = $request->validate([
            'status' => ['required', Rule::in(AssetService::MANUAL_STATUSES)],
            'reason' => ['required', 'string', 'max:255'],
        ], self::MESSAGES);
        $asset = $this->assets->changeStatus($id, (string) $data['status'], (string) $data['reason'], $actor);

        return $this->respond($request, 'Đã chuyển tài sản sang "'.$asset->status_label.'".', $id, $asset);
    }

    /**
     * D11.08, D11.10: Đính kèm hóa đơn mua / phiếu bảo hành.
     */
    public function attach(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireAssetAccess();
        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'],
            'doc_kind' => ['required', Rule::in(array_keys(AssetService::DOC_KINDS))],
            'title' => ['nullable', 'string', 'max:160'],
        ], self::MESSAGES);
        $docId = $this->assets->attachDocument($id, $request->file('file'), (string) $data['doc_kind'], (string) ($data['title'] ?? ''), $actor);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã đính kèm chứng từ.', 'document_id' => $docId], 201);
        }

        return redirect()->route('d11.assets.show', $id)->with('success', 'Đã đính kèm chứng từ.');
    }

    public function document(int $id, int $docId): StreamedResponse
    {
        $actor = $this->requireAssetAccess();
        $doc = $this->assets->findDocument($id, $docId, AssetService::canSeeCost($actor));
        abort_unless(Storage::disk('local')->exists($doc->file_path), 404, 'Tệp chứng từ không còn trên máy chủ.');

        return Storage::disk('local')->download($doc->file_path, basename((string) $doc->file_path));
    }

    /**
     * D11.17: Thanh lý tài sản.
     */
    public function dispose(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireAssetAccess();
        $data = $request->validate([
            'disposed_on' => ['required', 'date_format:Y-m-d'],
            'proceeds' => ['required', ...self::MONEY_RULES],
            'method' => ['required', Rule::in(['cash', 'bank'])],
            'reason' => ['required', 'string', 'max:255'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::MESSAGES);
        $result = $this->disposals->dispose($id, $data, $actor, (string) $data['request_key']);
        $message = 'Đã thanh lý tài sản. Giá trị còn lại '.MoneyService::formatVnd($result['book_value'])
            .', tiền thu '.MoneyService::formatVnd($result['proceeds'])
            .', chênh lệch '.MoneyService::formatVnd($result['gain_loss']).'.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $result], $result['replayed'] ? 200 : 201);
        }

        return redirect()->route('d11.assets.show', $id)->with('success', $message);
    }

    /**
     * D11.03, D11.05, D11.12, D11.14: Lập lịch bảo trì / vệ sinh hoặc ghi nhận sự cố sửa chữa.
     */
    public function scheduleMaintenance(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $actor = $this->requireAssetAccess();
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(MaintenanceService::KINDS))],
            'scheduled_on' => ['required', 'date_format:Y-m-d'],
            'performed_by' => ['nullable', 'integer', 'exists:users,id'],
            'vendor_name' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:255'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::MESSAGES);
        $result = $this->maintenances->schedule($id, $data, $actor, (string) $data['request_key']);
        $record = $result['maintenance'];
        $message = 'Đã ghi '.mb_strtolower($record->kind_label).' ngày '.$record->scheduled_on.'.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $record, 'replayed' => $result['replayed']], $result['replayed'] ? 200 : 201);
        }

        return redirect()->route('d11.assets.show', $id)->with('success', $message);
    }

    /**
     * D11.14: Hoàn thành bảo trì / sửa chữa (tùy chọn hẹn lần kế tiếp).
     */
    public function completeMaintenance(Request $request, int $maintenanceId): RedirectResponse|JsonResponse
    {
        $actor = $this->requireAssetAccess();
        $data = $request->validate([
            'completed_on' => ['required', 'date_format:Y-m-d'],
            'next_scheduled_on' => ['nullable', 'date_format:Y-m-d'],
            'work_done' => ['nullable', 'string', 'max:2000'],
            'vendor_name' => ['nullable', 'string', 'max:120'],
        ], self::MESSAGES);
        $result = $this->maintenances->complete($maintenanceId, $data, $actor);
        $record = $result['maintenance'];

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã hoàn thành công việc.', 'data' => $record, 'next_id' => $result['next_id']]);
        }

        return redirect()->route('d11.assets.show', $record->business_asset_id)->with('success', 'Đã hoàn thành công việc.');
    }

    public function cancelMaintenance(Request $request, int $maintenanceId): RedirectResponse|JsonResponse
    {
        $actor = $this->requireAssetAccess();
        $data = $request->validate(['reason' => ['required', 'string', 'max:255']], self::MESSAGES);
        $record = $this->maintenances->cancel($maintenanceId, (string) $data['reason'], $actor);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Đã hủy lịch.', 'data' => $record]);
        }

        return redirect()->route('d11.assets.show', $record->business_asset_id)->with('success', 'Đã hủy lịch.');
    }

    /**
     * D11.15: Ghi chi phí sửa chữa / bảo trì, liên kết phiếu chi, không trùng.
     */
    public function maintenanceCost(Request $request, int $maintenanceId): RedirectResponse|JsonResponse
    {
        $actor = $this->requireAssetAccess();
        $data = $request->validate([
            'cost' => ['required_unless:method,link_voucher', 'nullable', 'integer', 'min:1', 'max:100000000000'],
            'method' => ['required', Rule::in(array_keys(MaintenanceService::COST_METHODS))],
            'finance_voucher_id' => ['required_if:method,link_voucher', 'nullable', 'integer', 'exists:finance_vouchers,id'],
            'request_key' => ['required', 'string', 'max:100'],
        ], self::MESSAGES + ['cost.min' => 'Chi phí phải lớn hơn 0.']);
        $cost = isset($data['cost']) && $data['cost'] !== null ? (int) $data['cost'] : null;
        $voucherId = isset($data['finance_voucher_id']) && $data['finance_voucher_id'] !== null ? (int) $data['finance_voucher_id'] : null;
        $result = $this->maintenances->recordCost($maintenanceId, $cost, (string) $data['method'], $actor, (string) $data['request_key'], $voucherId);
        $record = $result['maintenance'];
        $message = 'Đã ghi chi phí '.MoneyService::formatVnd((int) $record->cost).($result['voucher_id'] ? ' và phiếu chi.' : ' (chưa ghi phiếu chi).');

        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $record, 'voucher_id' => $result['voucher_id'], 'replayed' => $result['replayed']], $result['replayed'] ? 200 : 201);
        }

        return redirect()->route('d11.assets.show', $record->business_asset_id)->with('success', $message);
    }

    private function requireAssetAccess(): object
    {
        $user = Auth::guard('web')->user();
        abort_unless(
            $user && (! isset($user->active) || $user->active) && AssetService::canAccess($user),
            403,
            'Chức năng quản lý tài sản chỉ dành cho Chủ quán, Kế toán hoặc vai trò được cấp quyền tài sản.'
        );

        return $user;
    }

    private function respond(Request $request, string $message, int $id, object $asset): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $asset]);
        }

        return redirect()->route('d11.assets.show', $id)->with('success', $message);
    }
}
