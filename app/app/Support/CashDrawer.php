<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * The single cash drawer and its sales shifts (BR-04).
 */
class CashDrawer
{
    /**
     * The shift currently open, if any.
     */
    public static function current(bool $lock = false): ?object
    {
        $query = DB::table('cash_shifts')->where('status', 'open');
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /**
     * The open shift, or stop the request when money is handled without one.
     */
    public static function requireOpen(): object
    {
        $shift = self::current(true);
        abort_unless($shift, 409, 'Chưa mở ca bán hàng. Hãy mở ca và nhập tiền đầu ca trước khi thu hoặc hoàn tiền.');

        return $shift;
    }

    /**
     * Money totals of a shift; expected cash = opening + cash in − cash out (BR-04).
     *
     * @return array{opening: int, cash_sales: int, transfer_sales: int, cash_refunds: int, transfer_refunds: int, cash_in: int, cash_out: int, expected: int, payments_count: int}
     */
    public static function summary(object $shift): array
    {
        $payments = DB::table('payments')->where('cash_shift_id', $shift->id)->where('status', 'succeeded')
            ->selectRaw('method, SUM(amount) as total, COUNT(*) as count')->groupBy('method')->get()->keyBy('method');
        $refunds = DB::table('refunds')->where('cash_shift_id', $shift->id)
            ->selectRaw('method, SUM(amount) as total')->groupBy('method')->pluck('total', 'method');
        $movements = DB::table('cash_movements')->where('cash_shift_id', $shift->id)
            ->selectRaw('type, SUM(amount) as total')->groupBy('type')->pluck('total', 'type');
        $summary = [
            'opening' => (int) $shift->opening_cash,
            'cash_sales' => (int) ($payments['cash']->total ?? 0),
            'transfer_sales' => (int) ($payments['transfer']->total ?? 0),
            'cash_refunds' => (int) ($refunds['cash'] ?? 0),
            'transfer_refunds' => (int) ($refunds['transfer'] ?? 0),
            'cash_in' => (int) ($movements['in'] ?? 0),
            'cash_out' => (int) ($movements['out'] ?? 0),
            'payments_count' => (int) $payments->sum('count'),
        ];
        $summary['expected'] = $summary['opening'] + $summary['cash_sales'] + $summary['cash_in'] - $summary['cash_out'] - $summary['cash_refunds'];

        return $summary;
    }
}
