<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\OnlineReservations;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('orders:release-unpaid-online')]
#[Description('Cancel storefront orders that stay unpaid for 24 hours and return their stock')]
class ReleaseUnpaidOnlineOrders extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(OnlineReservations $reservations): int
    {
        $counts = ['paid' => 0, 'waiting' => 0, 'released' => 0, 'skipped' => 0];
        $failures = 0;
        Order::query()->where('channel', 'ONLINE')->where('status', 'PENDING')
            ->where('createdAt', '<=', now()->subHours(OnlineReservations::HOURS))
            ->chunkById(100, function ($orders) use ($reservations, &$counts, &$failures): void {
                foreach ($orders as $order) {
                    try {
                        $counts[$reservations->review($order)]++;
                    } catch (\Throwable $exception) {
                        report($exception);
                        $failures++;
                    }
                }
            });
        $this->info("Released {$counts['released']} unpaid orders; {$counts['paid']} were paid; {$counts['waiting']} are waiting for the payment company.");

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }
}
