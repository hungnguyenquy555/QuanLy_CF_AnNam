<?php

namespace App\Domains\System\Services\F04_Audit;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\RbacService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Tra cứu, phân trang, che dữ liệu và xuất nhật ký hoạt động trong phạm vi được phép (F04.15..F04.17).
 * Chỉ đọc: không có thao tác sửa/xóa nhật ký.
 */
final class AuditQueryService
{
    public const EXPORT_LIMIT = 5000;

    /**
     * Truy vấn gốc đã giới hạn theo phạm vi chi nhánh của người xem.
     * Chủ quán xem mọi chi nhánh; vai trò khác chỉ xem chi nhánh được gán (và log không gắn chi nhánh).
     */
    public function scopedQuery(object $viewer): Builder
    {
        $query = DB::table('audit_logs as a')->leftJoin('users as u', 'u.id', '=', 'a.user_id');

        if (in_array('owner', RbacService::rolesOf($viewer), true)) {
            return $query;
        }

        $branchIds = DB::table('user_roles')->where('user_id', $viewer->id)->whereNotNull('branch_id')->pluck('branch_id')
            ->push($viewer->branch_id ?? null)->filter()->map(fn (mixed $id): int => (int) $id)->unique()->values()->all();

        if ($branchIds !== []) {
            $query->where(fn (Builder $inner) => $inner->whereNull('a.branch_id')->orWhereIn('a.branch_id', $branchIds));
        }

        return $query;
    }

    /**
     * F04.15 + F04.16: Lọc theo nhân viên, thao tác, nhóm, tài nguyên, mức độ, thời gian, từ khóa.
     *
     * @param  array<string, mixed>  $filters
     */
    public function filteredQuery(object $viewer, array $filters): Builder
    {
        $query = $this->scopedQuery($viewer);

        if (! empty($filters['user_id'])) {
            $query->where('a.user_id', (int) $filters['user_id']);
        }
        if (! empty($filters['action'])) {
            $action = (string) $filters['action'];
            if (str_ends_with($action, '.')) {
                $query->where('a.action', 'like', $this->escapeLike($action).'%');
            } else {
                $query->where('a.action', $action);
            }
        }
        if (! empty($filters['category']) && isset(AuditCatalog::CATEGORIES[$filters['category']])) {
            AuditCatalog::whereMatchesAny($query, 'a.action', AuditCatalog::CATEGORIES[$filters['category']]['patterns']);
        }
        if (! empty($filters['severity'])) {
            AuditCatalog::applySeverityFilter($query, 'a.action', (string) $filters['severity']);
        }
        if (! empty($filters['subject_type'])) {
            $query->where('a.subject_type', (string) $filters['subject_type']);
        }
        if (! empty($filters['subject_id'])) {
            $query->where('a.subject_id', (int) $filters['subject_id']);
        }
        if (! empty($filters['request_id'])) {
            $query->where('a.request_id', (string) $filters['request_id']);
        }
        if (! empty($filters['branch_id'])) {
            $query->where('a.branch_id', (int) $filters['branch_id']);
        }
        if (! empty($filters['from'])) {
            $query->where('a.created_at', '>=', $filters['from'].' 00:00:00');
        }
        if (! empty($filters['to'])) {
            $query->where('a.created_at', '<=', $filters['to'].' 23:59:59');
        }
        if (! empty($filters['q'])) {
            $term = '%'.$this->escapeLike((string) $filters['q']).'%';
            $query->where(fn (Builder $inner) => $inner->where('a.action', 'like', $term)
                ->orWhere('a.subject_type', 'like', $term)
                ->orWhere('a.reason', 'like', $term)
                ->orWhere('u.name', 'like', $term));
        }

        return $query->select('a.*', 'u.name as user_name', 'u.role as user_role');
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginate(object $viewer, array $filters, int $perPage = 50): LengthAwarePaginator
    {
        $perPage = max(10, min(100, $perPage));

        return $this->filteredQuery($viewer, $filters)
            ->orderByDesc('a.id')
            ->paginate($perPage)
            ->withQueryString()
            ->through(fn (object $row): array => $this->present($row));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(object $viewer, int $id): ?array
    {
        $row = $this->scopedQuery($viewer)->where('a.id', $id)
            ->select('a.*', 'u.name as user_name', 'u.role as user_role')->first();

        return $row ? $this->present($row) : null;
    }

    /**
     * F04.17: Dữ liệu xuất (đã che bí mật, tối đa EXPORT_LIMIT dòng mới nhất).
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    public function exportRows(object $viewer, array $filters): Collection
    {
        return $this->filteredQuery($viewer, $filters)
            ->orderByDesc('a.id')
            ->limit(self::EXPORT_LIMIT)
            ->get()
            ->map(fn (object $row): array => $this->present($row));
    }

    /**
     * Chuyển các dòng đã che sang CSV (UTF-8 BOM, chống chèn công thức bảng tính).
     *
     * @param  iterable<array<string, mixed>>  $rows
     */
    public function toCsv(iterable $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, ['ID', 'Thời gian', 'Người thực hiện', 'Vai trò', 'Mã thao tác', 'Thao tác', 'Nhóm', 'Mức độ', 'Đối tượng', 'Mã đối tượng', 'Lý do', 'Request ID', 'IP', 'Chi tiết', 'Trước', 'Sau'], escape: '\\');
        foreach ($rows as $row) {
            $cells = [
                $row['id'], $row['created_at'], $row['actor_name'], $row['actor_role'], $row['action'], $row['action_label'],
                $row['category_label'], $row['severity_label'], $row['subject_type'], $row['subject_id'], $row['reason'],
                $row['request_id'], $row['ip_address'],
                $this->json($row['details']), $this->json($row['before']), $this->json($row['after']),
            ];
            fputcsv($handle, array_map(fn (mixed $cell): string => $this->safeCell($cell), $cells), escape: '\\');
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * Danh sách nhân viên xuất hiện làm bộ lọc.
     *
     * @return Collection<int, object>
     */
    public function actors(): Collection
    {
        return DB::table('users')->orderBy('name')->get(['id', 'name', 'role']);
    }

    /**
     * Loại tài nguyên đã có trong nhật ký để lọc.
     *
     * @return Collection<int, string>
     */
    public function subjectTypes(): Collection
    {
        return DB::table('audit_logs')->distinct()->orderBy('subject_type')->pluck('subject_type');
    }

    /**
     * Chuẩn hóa một dòng log để hiển thị/xuất; che bí mật cả với log cũ ghi trước khi có AuditService.
     *
     * @return array<string, mixed>
     */
    public function present(object $row): array
    {
        $category = AuditCatalog::categoryOf((string) $row->action);
        $severity = AuditCatalog::severityOf((string) $row->action);

        return [
            'id' => (int) $row->id,
            'created_at' => (string) $row->created_at,
            'user_id' => $row->user_id !== null ? (int) $row->user_id : null,
            'actor_name' => $row->user_name ?? null,
            'actor_role' => $row->user_role ?? null,
            'action' => (string) $row->action,
            'action_label' => AuditCatalog::label((string) $row->action),
            'category' => $category,
            'category_label' => $category ? AuditCatalog::CATEGORIES[$category]['label'] : null,
            'severity' => $severity,
            'severity_label' => AuditCatalog::SEVERITY_LABELS[$severity],
            'subject_type' => (string) $row->subject_type,
            'subject_id' => (int) $row->subject_id,
            'branch_id' => isset($row->branch_id) ? (int) $row->branch_id : null,
            'reason' => $row->reason ?? null,
            'request_id' => $row->request_id ?? null,
            'ip_address' => $row->ip_address ?? null,
            'details' => $this->decodeMasked($row->details ?? null),
            'before' => $this->decodeMasked($row->before_snapshot ?? null),
            'after' => $this->decodeMasked($row->after_snapshot ?? null),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeMasked(?string $json): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }
        $decoded = json_decode($json, true);

        return is_array($decoded) ? AuditService::maskSensitive($decoded) : null;
    }

    private function json(?array $value): string
    {
        return $value === null ? '' : (string) json_encode($value, JSON_UNESCAPED_UNICODE);
    }

    private function safeCell(mixed $cell): string
    {
        $text = (string) ($cell ?? '');
        if ($text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$text;
        }

        return $text;
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }
}
