<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Split each refund into money given back from an overpayment (credit) and a revenue adjustment, so reports
     * no longer subtract a refund of a cancelled, already-excluded item a second time.
     */
    public function up(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->unsignedBigInteger('revenue_adjustment')->default(0)->after('amount');
        });

        // Existing refunds: replay them in order. The part above the guest's credit at that moment is the adjustment.
        $orderIds = DB::table('refunds')->distinct()->pluck('order_id');
        foreach ($orderIds as $orderId) {
            $order = DB::table('orders')->find($orderId);
            $subtotal = (int) DB::table('order_items as i')->join('order_batches as b', 'b.id', '=', 'i.order_batch_id')
                ->where('b.order_id', $orderId)->where('b.status', 'confirmed')->where('i.status', '!=', 'cancelled')->sum('i.line_total');
            $payable = $subtotal - min((int) $order->discount_amount, $subtotal);
            $refunded = 0;
            $adjusted = 0;
            foreach (DB::table('refunds')->where('order_id', $orderId)->orderBy('created_at')->orderBy('id')->get() as $refund) {
                $paid = (int) DB::table('payments')->where('order_id', $orderId)->where('status', 'succeeded')
                    ->where('created_at', '<=', $refund->created_at)->sum('amount');
                $credit = max(0, ($paid - $refunded) - ($payable - $adjusted));
                $adjustment = max(0, (int) $refund->amount - $credit);
                DB::table('refunds')->where('id', $refund->id)->update(['revenue_adjustment' => $adjustment]);
                $refunded += (int) $refund->amount;
                $adjusted += $adjustment;
            }
        }
    }

    public function down(): void
    {
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropColumn('revenue_adjustment');
        });
    }
};
