<?php

namespace App\Domains\Shared;

use Illuminate\Support\Facades\DB;

/**
 * Concurrency-safe document code generator per prefix, branch and period (F05.14, F05.15, B05.01).
 */
final class DocumentSequenceService
{
    public static function next(string $prefix, ?int $branchId = null, ?string $period = null, int $pad = 5): string
    {
        $cleanPrefix = strtoupper(trim($prefix));
        $resolvedBranch = $branchId ?? 0;
        $resolvedPeriod = $period ?? now()->format('Ymd');

        $seq = DB::transaction(function () use ($cleanPrefix, $resolvedBranch, $resolvedPeriod): int {
            $row = DB::table('document_sequences')
                ->where('prefix', $cleanPrefix)
                ->where('branch_id', $resolvedBranch)
                ->where('period', $resolvedPeriod)
                ->lockForUpdate()
                ->first();

            if ($row) {
                $nextVal = (int) $row->current_number + 1;
                DB::table('document_sequences')->where('id', $row->id)->update([
                    'current_number' => $nextVal,
                    'updated_at' => now(),
                ]);

                return $nextVal;
            }

            DB::table('document_sequences')->insert([
                'prefix' => $cleanPrefix,
                'branch_id' => $resolvedBranch,
                'period' => $resolvedPeriod,
                'current_number' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return 1;
        }, 3);

        $branchPart = $resolvedBranch > 0 ? 'B'.$resolvedBranch.'-' : '';
        $periodPart = $resolvedPeriod === 'global' ? '' : $resolvedPeriod.'-';

        return $cleanPrefix.'-'.$branchPart.$periodPart.str_pad((string) $seq, $pad, '0', STR_PAD_LEFT);
    }
}
