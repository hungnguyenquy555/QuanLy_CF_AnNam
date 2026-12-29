<?php

namespace App\Http\Controllers;

use App\Domains\Shared\RbacService;
use App\Domains\System\Services\F02_Rbac\PermissionCatalog;
use App\Domains\System\Services\F03_Notification\NotificationInbox;
use App\Domains\System\Services\F07_SecurityBackup\BackupService;
use App\Models\User;
use App\Support\BackupVault;
use App\Support\SchedulerHeartbeat;
use App\Support\StaffRoles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\Process\Process;
use Throwable;

class SystemController extends Controller
{
    public function index(NotificationInbox $inbox): View
    {
        $this->role(['owner']);
        $branches = DB::table('branches')->orderBy('name')->get();
        $integrations = DB::table('system_integrations')->orderBy('kind')->orderBy('name')->get();
        $documents = DB::table('document_records as d')->leftJoin('users as u', 'u.id', '=', 'd.uploaded_by')
            ->select('d.*', 'u.name as uploader_name')->orderByDesc('d.id')->limit(50)->get();
        $insights = DB::table('ai_insights as a')->join('users as u', 'u.id', '=', 'a.created_by')
            ->select('a.*', 'u.name as creator_name')->orderByDesc('a.id')->limit(20)->get();

        $backups = BackupVault::localFiles()->reverse()->take(30)->map(fn (string $path): array => [
            'name' => basename($path),
            'size' => (int) filesize($path),
            'mtime' => (int) filemtime($path),
            'encrypted' => BackupVault::isEncrypted($path),
        ])->values();

        return view('admin.system', [
            'branches' => $branches,
            'permissionRoles' => StaffRoles::assignable(),
            'permissionGroups' => self::permissionGroups(),
            'rolePermissions' => array_map(fn (string $role): array => RbacService::permissionsOfRole($role), array_combine($roles = array_keys(StaffRoles::assignable()), $roles)),
            'staff' => User::query()->where('active', true)->orderBy('name')->get(['id', 'name', 'role']),
            'sentMessages' => $inbox->sentMessages(),
            'integrations' => $integrations,
            'documents' => $documents,
            'insights' => $insights,
            'backups' => $backups,
            'backupConfigured' => BackupVault::key() !== null && BackupVault::disk() !== null,
            'schedulerIsAlive' => SchedulerHeartbeat::isAlive(),
            'schedulerLastBeat' => SchedulerHeartbeat::lastBeat(),
        ]);
    }

    /**
     * Back up right now, e.g. before a big change (F07.12).
     */
    public function backup(BackupService $backups): RedirectResponse
    {
        $this->role(['owner']);
        $page = redirect()->to(route('admin.system').'#tab=sao-luu');
        try {
            $result = $backups->run(30);
        } catch (Throwable $exception) {
            report($exception);

            return $page->withErrors('Chưa sao lưu được: '.$exception->getMessage());
        }
        $this->audit('system.backup_created', 'system', 0, ['file' => basename($result['path']), 'offsite' => $result['offsite'] !== null]);
        if ($result['offsite_error'] !== null) {
            return $page->withErrors('Đã sao lưu trên máy này nhưng chưa gửi được bản sao ra ngoài máy: '.$result['offsite_error']);
        }

        return $page->with('success', 'Đã sao lưu và mở thử thành công'.($result['offsite'] === null ? '. Bản này mới chỉ nằm trên máy quán.' : ', bản mã hóa đã nằm ngoài máy quán.'));
    }

    /**
     * The permissions an owner can hand out, by topic. Managing staff, roles and settings stays with the owner.
     *
     * @return list<array{label: string, permissions: array<string, string>}>
     */
    private static function permissionGroups(): array
    {
        $groups = array_map(fn (array $group): array => [
            'label' => $group['label'], 'permissions' => array_diff_key($group['permissions'], array_flip(PermissionCatalog::OWNER_ONLY)),
        ], array_values(PermissionCatalog::GROUPS));

        return array_values(array_filter($groups, fn (array $group): bool => $group['permissions'] !== []));
    }

    public function savePermissions(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'allowed' => 'nullable|array',
            'allowed.*' => 'string|max:100',
        ]);
        $chosen = array_fill_keys($data['allowed'] ?? [], true);
        $codes = array_merge(...array_map(fn (array $group): array => array_keys($group['permissions']), self::permissionGroups()));
        DB::transaction(function () use ($chosen, $codes): void {
            $changes = [];
            foreach (array_keys(StaffRoles::assignable()) as $role) {
                $held = RbacService::permissionsOfRole($role);
                foreach ($codes as $code) {
                    $allow = isset($chosen[$role.'|'.$code]);
                    // Untouched boxes are not saved, so the usual permissions of a role stay the usual ones.
                    if ($allow === in_array($code, $held, true)) {
                        continue;
                    }
                    DB::table('role_permissions')->updateOrInsert(
                        ['role' => $role, 'permission' => $code],
                        fn (bool $exists): array => ['allowed' => $allow, 'updated_at' => now()] + ($exists ? [] : ['created_at' => now()]),
                    );
                    $changes[StaffRoles::label($role)][$allow ? 'added' : 'removed'][] = $code;
                }
            }
            if ($changes !== []) {
                $this->audit('system.permissions_updated', 'role_permissions', 0, ['changes' => $changes]);
            }
        });

        return back()->with('success', 'Đã lưu ma trận phân quyền.');
    }

    public function branch(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'code' => 'required|string|max:30|alpha_dash|unique:branches,code',
            'address' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:30',
        ]);
        $data['code'] = strtoupper($data['code']);
        $id = DB::table('branches')->insertGetId($data + ['active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->audit('system.branch_created', 'branch', $id, ['code' => $data['code']]);

        return back()->with('success', 'Đã thêm chi nhánh.');
    }

    /**
     * A message from the owner to one person or to everyone (F03.15).
     */
    public function notify(Request $request, NotificationInbox $inbox): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'user_id' => 'nullable|integer|exists:users,id',
            'title' => 'required|string|max:160',
            'message' => 'required|string|max:500',
            'level' => 'required|in:info,warning,danger,success',
            'link' => 'nullable|string|max:255',
        ]);
        $link = NotificationInbox::pageInThisWeb($data['link'] ?? null);
        if (! empty($data['link']) && $link === null) {
            throw ValidationException::withMessages(['link' => 'Chỉ dán được địa chỉ một trang trong web này, ví dụ '.route('d06.index').'.']);
        }
        $readers = isset($data['user_id']) ? [(int) $data['user_id']] : User::query()->where('active', true)->pluck('id')->all();
        $inbox->send($readers, $data['title'], $data['message'], $data['level'], $link);
        $this->audit('system.notification_created', 'notification', 0, ['title' => $data['title'], 'readers' => count($readers)]);

        return back()->with('success', 'Đã gửi tin cho '.count($readers).' người.');
    }

    public function readNotification(int $id, NotificationInbox $inbox): RedirectResponse
    {
        return redirect($inbox->open((int) Auth::id(), $id) ?? route('admin.system'));
    }

    public function integration(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'kind' => 'required|string|max:40',
            'name' => 'required|string|max:120',
            'endpoint' => 'nullable|url:http,https|max:300',
            'secret' => 'nullable|string|max:500',
            'active' => 'nullable|boolean',
        ]);
        $config = array_filter([
            'endpoint' => $data['endpoint'] ?? null,
            'secret_set' => filled($data['secret'] ?? null),
        ], fn ($value) => $value !== null && $value !== '');
        $id = DB::table('system_integrations')->updateOrInsert(
            ['kind' => $data['kind'], 'name' => $data['name']],
            ['config' => json_encode($config, JSON_UNESCAPED_UNICODE), 'active' => $request->boolean('active'),
                'last_status' => 'configured', 'updated_at' => now(), 'created_at' => now()],
        );
        $this->audit('system.integration_configured', 'integration', 0, ['kind' => $data['kind'], 'name' => $data['name']]);

        return back()->with('success', 'Đã lưu cấu hình tích hợp.');
    }

    public function documentUpload(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'kind' => 'required|in:invoice,receipt,contract,id_card,other',
            'title' => 'required|string|max:160',
            'file' => 'required|file|mimes:pdf,png,jpg,jpeg,webp|max:10240',
        ]);
        $path = $request->file('file')->store('documents', 'local');
        abort_unless($path, 422, 'Không lưu được tài liệu.');
        $id = DB::table('document_records')->insertGetId([
            'kind' => $data['kind'], 'title' => $data['title'], 'file_path' => $path,
            'mime_type' => $request->file('file')->getMimeType(), 'status' => 'pending',
            'uploaded_by' => Auth::id(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        if (str_starts_with((string) $request->file('file')->getMimeType(), 'image/')) {
            $binary = config('cafe.tesseract');
            if (! $binary && is_file('C:/Program Files/Tesseract-OCR/tesseract.exe')) {
                $binary = 'C:/Program Files/Tesseract-OCR/tesseract.exe';
            }
            if ($binary) {
                try {
                    $process = new Process([$binary, Storage::disk('local')->path($path), 'stdout', '-l', 'vie+eng']);
                    $process->setTimeout(60)->run();
                    if ($process->isSuccessful() && trim($process->getOutput()) !== '') {
                        DB::table('document_records')->where('id', $id)->update([
                            'status' => 'extracted',
                            'extracted_text' => mb_substr(trim($process->getOutput()), 0, 20000),
                            'updated_at' => now(),
                        ]);
                    }
                } catch (Throwable) {
                    // OCR is optional; the document remains available for manual review.
                }
            }
        }
        $this->audit('system.document_uploaded', 'document', $id, ['kind' => $data['kind']]);

        return back()->with('success', 'Đã tải tài liệu chờ xem xét.');
    }

    public function documentReview(Request $request, int $id): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'status' => 'required|in:reviewed,needs_recheck,rejected',
            'extracted_text' => 'nullable|string|max:20000',
            'review_note' => 'nullable|string|max:2000',
        ]);
        abort_unless(DB::table('document_records')->where('id', $id)->exists(), 404);
        DB::table('document_records')->where('id', $id)->update([
            'status' => $data['status'],
            'extracted_text' => $data['extracted_text'] ?? null,
            'review_note' => $data['review_note'] ?? null,
            'reviewed_by' => Auth::id(),
            'reviewed_at' => now(),
            'updated_at' => now(),
        ]);
        $this->audit('system.document_reviewed', 'document', $id, ['status' => $data['status']]);

        return back()->with('success', 'Đã lưu kết quả tài liệu.');
    }

    public function aiGenerate(Request $request): RedirectResponse
    {
        $this->role(['owner']);
        $data = $request->validate([
            'kind' => 'required|in:daily_summary,revenue_alert,stock_alert',
            'input_summary' => 'required|string|max:5000',
        ]);
        $output = match ($data['kind']) {
            'daily_summary' => "Tóm tắt vận hành do quy tắc tạo:\n".$data['input_summary'],
            'revenue_alert' => "Cảnh báo doanh thu cần kiểm tra:\n".$data['input_summary'],
            'stock_alert' => "Cảnh báo kho cần kiểm kê:\n".$data['input_summary'],
        };
        DB::table('ai_insights')->insert([
            'kind' => $data['kind'], 'input_summary' => $data['input_summary'], 'output' => $output,
            'source' => 'rules', 'created_by' => Auth::id(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit('system.ai_summary_generated', 'ai_insight', 0, ['kind' => $data['kind']]);

        return back()->with('success', 'Đã tạo bản tóm tắt nội bộ bằng quy tắc.');
    }
}
