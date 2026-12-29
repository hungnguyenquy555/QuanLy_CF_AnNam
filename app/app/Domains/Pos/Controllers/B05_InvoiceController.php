<?php

namespace App\Domains\Pos\Controllers;

use App\Domains\Pos\Services\B05_Invoice\EinvoiceService;
use App\Domains\Pos\Services\B05_Invoice\InvoiceService;
use App\Domains\Pos\Services\B05_Invoice\LanPrinter;
use App\Domains\Pos\Services\B05_Invoice\PrinterException;
use App\Domains\Pos\Services\B05_Invoice\PrintJobService;
use App\Domains\Pos\Services\B05_Invoice\ReceiptPrinter;
use App\Domains\Pos\Services\B05_Invoice\ReceiptTemplateService;
use App\Domains\Shared\DomainController;
use App\Domains\Shared\RbacService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Module B05 — Quản lý hóa đơn & phiếu in (SRS B05.01..B05.15).
 */
final class B05_InvoiceController extends DomainController
{
    private const VIEW_ROLES = ['owner', 'manager', 'cashier', 'accountant'];

    private const ISSUE_ROLES = ['owner', 'manager', 'cashier'];

    private const FINANCE_ROLES = ['owner', 'manager', 'accountant'];

    private const TEMPLATE_ROLES = ['owner', 'manager'];

    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly PrintJobService $printJobs,
        private readonly ReceiptTemplateService $templates,
        private readonly EinvoiceService $einvoice
    ) {}

    /**
     * B05.07 — Tra cứu theo mã, đơn, ngày, trạng thái.
     */
    public function index(Request $request): View|JsonResponse
    {
        $this->requireRoles(self::VIEW_ROLES);
        $filters = $request->validate([
            'q' => 'nullable|string|max:60',
            'status' => 'nullable|in:issued,replaced',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
        ]);
        $list = $this->invoices->search($filters);

        if ($request->expectsJson()) {
            return response()->json($list);
        }

        return view('pos.b05.index', [
            'invoices' => $list, 'filters' => $filters,
            'canIssue' => $this->can(self::ISSUE_ROLES), 'canEditTemplate' => $this->can(self::TEMPLATE_ROLES),
            'canExport' => $this->can(self::FINANCE_ROLES),
        ]);
    }

    /**
     * B05.01/B05.02 — Phát hành phiếu tính tiền cho đơn đã hoàn tất (không tạo đơn/thanh toán mới).
     */
    public function issue(Request $request, int $orderId): RedirectResponse|JsonResponse
    {
        $this->requireRoles(self::ISSUE_ROLES);
        $result = $this->invoices->issueForOrder($orderId);
        $invoice = $result['invoice'];

        return $this->respond($request, ['id' => (int) $invoice->id, 'invoice_code' => $invoice->invoice_code, 'created' => $result['created']],
            $result['created'] ? 'Đã phát hành phiếu '.$invoice->invoice_code.'.' : 'Đơn đã có phiếu '.$invoice->invoice_code.'.',
            $result['created'] ? 201 : 200, route('b05.show', $invoice->id));
    }

    public function show(Request $request, int $id): View|JsonResponse
    {
        $this->requireRoles(self::VIEW_ROLES);
        $invoice = $this->invoices->find($id);
        $payload = $this->invoices->payload($invoice);
        $jobs = DB::table('print_jobs')->where('reference_type', 'invoice')->where('reference_id', $id)->orderByDesc('id')->get();
        $lineage = DB::table('invoices')->where('order_id', $invoice->order_id)->orderBy('id')->get(['id', 'invoice_code', 'status', 'adjusted_from_id']);
        $provider = $this->einvoice->provider();

        if ($request->expectsJson()) {
            return response()->json(['data' => ['invoice' => $invoice, 'payload' => $payload, 'print_jobs' => $jobs, 'lineage' => $lineage]]);
        }

        return view('pos.b05.show', [
            'invoice' => $invoice, 'payload' => $payload, 'jobs' => $jobs, 'lineage' => $lineage,
            'providerConfigured' => $provider->isConfigured(),
            'canIssue' => $this->can(self::ISSUE_ROLES), 'canFinance' => $this->can(self::FINANCE_ROLES),
            'canReplace' => $this->can(self::TEMPLATE_ROLES),
        ]);
    }

    /**
     * B05.02/B05.05 — Trang phiếu dựng từ snapshot; "reprint=1" chỉ thêm nhãn bản in lại.
     */
    public function receipt(Request $request, int $id): View
    {
        $this->requireRoles(self::VIEW_ROLES);
        $invoice = $this->invoices->find($id);

        return view('pos.b05.receipt', [
            'invoice' => $invoice, 'payload' => $this->invoices->payload($invoice), 'reprint' => $request->boolean('reprint'),
        ]);
    }

    /**
     * B05.03/B05.04 — Tạo print job (lần đầu hoặc in lại); idempotent theo request_key.
     */
    public function print(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(self::ISSUE_ROLES);
        $data = $request->validate([
            'request_key' => 'required|string|max:60',
            'printer_name' => 'nullable|string|max:80',
            'paper_mm' => 'nullable|in:58,80',
        ]);
        $invoice = $this->invoices->find($id);
        abort_unless($invoice->status === 'issued', 422, 'Phiếu đã bị thay thế, hãy in phiếu mới.');

        $result = $this->idempotent('b05.print', $data['request_key'].':'.$id, $data, fn (): array => $this->printJobs->enqueue(
            $invoice, $data['request_key'], $data['printer_name'] ?? null, isset($data['paper_mm']) ? (int) $data['paper_mm'] : null
        ) + ['resource_type' => 'print_job', 'status_code' => 201]);
        $result['resource_id'] = $result['job_id'];
        if (LanPrinter::enabled()) {
            try {
                app(ReceiptPrinter::class)->printInvoiceJob((int) $result['job_id'], (int) $invoice->order_id);
            } catch (PrinterException $error) {
                abort_if($request->expectsJson(), 502, $error->getMessage());

                return redirect()->route('b05.show', $id)->with('warning', $error->getMessage());
            }

            return $this->respond($request, $result, 'Đã gửi phiếu tới máy in.', 201, route('b05.show', $id));
        }

        return $this->respond($request, $result, $result['is_reprint'] ? 'Đã tạo lệnh in lại (bản '.$result['copy_no'].').' : 'Đã tạo lệnh in.', 201, route('b05.show', $id));
    }

    /**
     * B05.06 — Gửi email phiếu.
     */
    public function email(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(self::ISSUE_ROLES);
        $data = $request->validate(['email' => 'required|email:rfc|max:160', 'confirm_address' => 'accepted']);
        $invoice = $this->invoices->find($id);
        $result = $this->invoices->email($invoice, $data['email']);
        if (! $result['sent']) {
            abort(502, 'Không gửi được email, vui lòng thử lại.');
        }

        return $this->respond($request, $result, 'Đã gửi phiếu tới '.$data['email'].'.', 200, route('b05.show', $id));
    }

    /**
     * B05.12 — Phiếu thay thế liên kết phiếu gốc.
     */
    public function replace(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(self::TEMPLATE_ROLES);
        $data = $request->validate(['request_key' => 'required|string|max:60', 'reason' => 'required|string|max:255']);
        $this->invoices->find($id);

        $result = $this->idempotent('b05.replace', $data['request_key'].':'.$id, $data, function () use ($id, $data): array {
            $done = $this->invoices->replace($id, $data['reason']);

            return ['invoice_id' => (int) $done['invoice']->id, 'invoice_code' => $done['invoice']->invoice_code, 'resource_type' => 'invoice',
                'resource_id' => (int) $done['invoice']->id, 'status_code' => 201];
        });

        return $this->respond($request, $result, 'Đã phát hành phiếu thay thế '.$result['invoice_code'].'.', 201, route('b05.show', $result['invoice_id']));
    }

    /**
     * B05.13/B05.14 — Gửi/thử lại phát hành hóa đơn điện tử.
     */
    public function einvoice(Request $request, int $id): RedirectResponse|JsonResponse
    {
        $this->requireRoles(self::FINANCE_ROLES);
        $this->invoices->find($id);
        $result = $this->einvoice->submit($id);

        return $this->respond($request, $result, $result['message'], 200, route('b05.show', $id));
    }

    /**
     * B05.08–B05.11 — Mẫu phiếu, logo, thông tin quán, cuối phiếu.
     */
    public function template(Request $request): View|JsonResponse
    {
        $this->requireRoles(self::TEMPLATE_ROLES);
        $tpl = $this->templates->current();
        if ($request->expectsJson()) {
            return response()->json(['data' => $tpl]);
        }

        return view('pos.b05.template', ['tpl' => $tpl]);
    }

    public function saveTemplate(Request $request): RedirectResponse|JsonResponse
    {
        $this->requireRoles(self::TEMPLATE_ROLES);
        $data = $request->validate([
            'legal_name' => 'nullable|string|max:150',
            'tax_code' => ['nullable', 'regex:/^[0-9\-]{10,14}$/'],
            'footer' => 'nullable|string|max:300',
            'policy' => 'nullable|string|max:500',
            'qr_url' => ['nullable', 'url', 'max:255', 'regex:/^https:\/\//i'],
            'paper_mm' => 'required|in:58,80',
            'show_logo' => 'nullable|boolean',
            'show_table' => 'nullable|boolean',
            'show_payment_detail' => 'nullable|boolean',
            'logo' => 'nullable|file|mimetypes:image/png,image/jpeg|max:200',
            'remove_logo' => 'nullable|boolean',
        ]);
        $changes = $this->templates->save($data, $request->file('logo'), $request->boolean('remove_logo'));

        return $this->respond($request, ['changed' => array_keys($changes)], 'Đã lưu mẫu phiếu. Phiếu đã phát hành không bị thay đổi.', 200, route('b05.template'));
    }

    /**
     * B05.15 — Xuất CSV danh sách hóa đơn.
     */
    public function export(Request $request): StreamedResponse
    {
        $this->requireRoles(self::FINANCE_ROLES);
        $filters = $request->validate([
            'q' => 'nullable|string|max:60', 'status' => 'nullable|in:issued,replaced', 'from' => 'nullable|date', 'to' => 'nullable|date',
        ]);
        $rows = $this->invoices->exportRows($filters);

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($rows as $row) {
                fputcsv($out, array_map(fn ($cell) => is_string($cell) && preg_match('/^[=+\-@]/', $cell) ? "'".$cell : $cell, $row));
            }
            fclose($out);
        }, 'bao-cao-hoa-don-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @param  list<string>  $roles
     */
    private function can(array $roles): bool
    {
        return RbacService::hasAnyRole($roles);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function respond(Request $request, array $data, string $message, int $status, string $redirect): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => $data], $status);
        }

        return redirect($redirect)->with('status', $message);
    }
}
