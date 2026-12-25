<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\SaleRecorder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('payments:expire-pos-reservations')]
#[Description('Release stock reserved by unpaid POS sales after their fixed deadline')]
class ExpirePosReservations extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(SaleRecorder $sales): int
    {
        $count = 0;
        Order::query()->where('channel', 'POS')->where('paymentVerificationRequired', true)
            ->where('status', 'PENDING')->where('createdAt', '<=', now()->subMinutes(SaleRecorder::POS_RESERVATION_MINUTES))
            ->chunkById(100, function ($orders) use ($sales, &$count): void {
                foreach ($orders as $order) {
                    if ($sales->expirePosReservation($order)) {
                        $count++;
                    }
                }
            });
        $this->info("Released {$count} expired payment reservations.");

        return self::SUCCESS;
    }
}
