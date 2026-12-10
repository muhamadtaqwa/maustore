<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\ProductVariant;
use App\Services\StockContentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ExpireOrders extends Command
{
    protected $signature = 'orders:expire';
    protected $description = 'Expire pending orders yang udah lewat expired_at';

    public function handle(): int
    {
        $expired = Order::query()
            ->where('status', 'pending')
            ->whereNull('payment_proof') // Jangan expire order yang sudah diunggah buktinya
            ->whereNotNull('expired_at')
            ->where('expired_at', '<', now())
            ->with('items')
            ->get();

        if ($expired->isEmpty()) {
            $this->info('Gak ada order yang perlu di-expire.');
            return self::SUCCESS;
        }

        $count = 0;

        foreach ($expired as $order) {
            DB::transaction(function () use ($order) {
                $lockedOrder = Order::where('id', $order->id)->lockForUpdate()->first();
                if (!$lockedOrder || $lockedOrder->status !== 'pending') {
                    return;
                }

                // Restore stock & delivery_content unit
                foreach ($order->items as $item) {
                    if ($item->product_variant_id) {
                        $variant = ProductVariant::query()
                            ->where('id', $item->product_variant_id)
                            ->lockForUpdate()
                            ->first();
                        if ($variant) {
                            StockContentService::restoreToVariant(
                                $variant,
                                $item->delivery_content,
                                (int) $item->quantity
                            );
                        }
                    }
                }

                $lockedOrder->update([
                    'status' => 'expired',
                    'notes' => ($lockedOrder->notes ? $lockedOrder->notes . ' | ' : '') . 'Auto-expired at ' . now()->format('Y-m-d H:i:s'),
                ]);
            });

            $count++;

            Log::info('Order expired', [
                'invoice' => $order->invoice_number,
                'expired_at' => $order->expired_at,
            ]);
        }

        $this->info("✅ {$count} order berhasil di-expire.");
        return self::SUCCESS;
    }
}
