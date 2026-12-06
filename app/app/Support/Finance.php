<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Money outside sales (SRS D08 thu chi, D09 sổ quỹ). Other modules call only these methods,
 * so the signatures stay fixed; the finance package fills in the bodies.
 *
 * Category codes other modules may pass to postVoucher(): salary, supplier_debt, other_debt,
 * asset, maintenance, other_expense, other_income, capital_in, capital_out.
 * Fund codes: cash (the shop's cash fund), bank.
 */
final class Finance
{
    /**
     * Posted expenses (not capital withdrawals, not fund transfers) whose date falls in the range, in VND.
     */
    public static function expenseTotal(CarbonInterface $from, CarbonInterface $to): int
    {
        return (int) DB::table('finance_vouchers')->where('status', 'posted')->where('direction', 'out')
            ->whereNotIn('category_code', ['capital_out'])->whereBetween('created_at', [$from, $to])->sum('amount');
    }

    /**
     * Posted income that is not sales (not capital contributions, not fund transfers), in VND.
     */
    public static function otherIncomeTotal(CarbonInterface $from, CarbonInterface $to): int
    {
        return (int) DB::table('finance_vouchers')->where('status', 'posted')->where('direction', 'in')
            ->whereNotIn('category_code', ['capital_in'])->whereBetween('created_at', [$from, $to])->sum('amount');
    }

    /**
     * Posted expenses grouped by category name, largest first.
     *
     * @return array<string, int>
     */
    public static function expensesByCategory(CarbonInterface $from, CarbonInterface $to): array
    {
        return DB::table('finance_vouchers')->where('status', 'posted')->where('direction', 'out')
            ->whereBetween('created_at', [$from, $to])->selectRaw('category_code, SUM(amount) as total')
            ->groupBy('category_code')->orderByDesc('total')->pluck('total', 'category_code')
            ->map(fn ($total) => (int) $total)->all();
    }

    /**
     * Money in and out of all funds per day, from sales payments, refunds, vouchers and drawer movements.
     *
     * @return list<array{date: string, in: int, out: int, net: int}>
     */
    public static function cashFlow(CarbonInterface $from, CarbonInterface $to): array
    {
        $rows = DB::table('finance_cash_book')->whereBetween('occurred_at', [$from, $to])
            ->selectRaw("substr(created_at, 1, 10) as date, direction, SUM(amount) as total")
            ->groupBy('date', 'direction')->get();
        $byDay = [];
        for ($day = $from->startOfDay()->copy(); $day->lte($to->endOfDay()); $day = $day->addDay()) {
            $key = $day->toDateString();
            $in = (int) $rows->where('date', $key)->where('direction', 'in')->sum('total');
            $out = (int) $rows->where('date', $key)->where('direction', 'out')->sum('total');
            $byDay[] = ['date' => $key, 'in' => $in, 'out' => $out, 'net' => $in - $out];
        }

        return $byDay;
    }

    /**
     * Post a receipt ('in') or payment ('out') voucher on behalf of another module, such as paying a payroll,
     * a debt or an asset repair. The same $sourceKey never posts twice: the second call returns the first id.
     */
    public static function postVoucher(string $direction, string $categoryCode, int $amount, string $fund, string $description, string $sourceKey, ?int $userId = null): int
    {
        abort_unless(in_array($direction, ['in', 'out'], true), 422, 'Hướng phiếu thu/chi không hợp lệ.');
        abort_if($amount < 0, 422, 'Số tiền phiếu không hợp lệ.');
        $existing = DB::table('finance_vouchers')->where('source_key', $sourceKey)->value('id');
        if ($existing) {
            return (int) $existing;
        }
        $id = DB::table('finance_vouchers')->insertGetId([
            'direction' => $direction, 'category_code' => $categoryCode, 'amount' => $amount, 'fund' => $fund,
            'description' => mb_substr($description, 0, 255), 'source_key' => $sourceKey,
            'status' => 'posted', 'user_id' => $userId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('finance_cash_book')->insert([
            'occurred_at' => now(), 'fund' => $fund, 'direction' => $direction, 'amount' => $amount,
            'category_code' => $categoryCode, 'description' => mb_substr($description, 0, 255),
            'source_key' => 'voucher:'.$sourceKey, 'user_id' => $userId, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }
}
