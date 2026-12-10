<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\StockContentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BotSyncController extends Controller
{
    /**
     * Mengambil seluruh katalog produk dan varian untuk disinkronkan ke bot Telegram.
     * Mendukung ETag / If-None-Match (304 Not Modified) agar sangat ringan untuk shared hosting.
     */
    public function catalog(Request $request): JsonResponse
    {
        if (!$this->isAuthorized($request)) {
            return response()->json(['ok' => false, 'message' => 'Unauthorized'], 401);
        }

        $pMeta = Product::query()
            ->selectRaw('COUNT(*) as cnt, COALESCE(MAX(updated_at), "") as max_upd')
            ->first();
        $vMeta = ProductVariant::query()
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(stock), 0) as sum_stock, COALESCE(MAX(updated_at), "") as max_upd')
            ->first();

        $etag = '"' . md5(implode('|', [
            (string) ($pMeta->cnt ?? 0),
            (string) ($pMeta->max_upd ?? ''),
            (string) ($vMeta->cnt ?? 0),
            (string) ($vMeta->sum_stock ?? 0),
            (string) ($vMeta->max_upd ?? ''),
        ])) . '"';

        $ifNoneMatch = trim((string) $request->header('If-None-Match', ''));
        if ($ifNoneMatch !== '' && $ifNoneMatch === $etag) {
            return response()->json(null, 304, ['ETag' => $etag]);
        }

        $products = Product::query()
            ->with(['variants' => fn ($q) => $q->orderBy('id')])
            ->orderBy('id')
            ->get()
            ->map(fn (Product $product) => [
                'id' => $product->id,
                'name' => $product->name,
                'slug' => $product->slug,
                'description' => $product->description,
                'is_active' => (bool) $product->is_active,
                'updated_at' => $product->updated_at?->toIso8601String(),
                'variants' => $product->variants->map(fn (ProductVariant $variant) => [
                    'id' => $variant->id,
                    'name' => $variant->name,
                    'duration' => $variant->duration,
                    'account_type' => $variant->account_type,
                    'price' => (float) $variant->price,
                    'stock' => (int) $variant->stock,
                    'delivery_type' => $variant->delivery_type,
                    'delivery_content' => $variant->delivery_content,
                    'is_active' => (bool) $variant->is_active,
                    'updated_at' => $variant->updated_at?->toIso8601String(),
                ])->values(),
            ])->values();

        return response()->json([
            'ok' => true,
            'synced_at' => now()->toIso8601String(),
            'products' => $products,
        ], 200, ['ETag' => $etag]);
    }

    /**
     * Memotong stok varian saat terjadi pembelian atau reservasi QRIS di bot Telegram.
     */
    public function deductStock(Request $request): JsonResponse
    {
        if (!$this->isAuthorized($request)) {
            return response()->json(['ok' => false, 'message' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'variant_id' => 'required|integer|exists:product_variants,id',
            'qty' => 'required|integer|min:1|max:100',
            'reason' => 'nullable|string|max:100',
        ]);

        return DB::transaction(function () use ($validated) {
            $variant = ProductVariant::query()
                ->where('id', $validated['variant_id'])
                ->lockForUpdate()
                ->firstOrFail();

            if ($variant->stock < $validated['qty']) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Stok web tidak mencukupi.',
                    'stock' => (int) $variant->stock,
                ], 409);
            }

            $consumed = StockContentService::consumeFromVariant($variant, (int) $validated['qty']);

            Log::info('Bot sync: stock deducted', [
                'variant_id' => $variant->id,
                'qty' => $validated['qty'],
                'remaining' => (int) $variant->fresh()->stock,
                'reason' => $validated['reason'] ?? null,
            ]);

            return response()->json([
                'ok' => true,
                'variant_id' => $variant->id,
                'stock' => (int) $variant->fresh()->stock,
                'consumed' => $consumed,
            ]);
        });
    }

    /**
     * Mengembalikan stok varian saat tagihan QRIS di bot Telegram dibatalkan atau kedaluwarsa.
     */
    public function restoreStock(Request $request): JsonResponse
    {
        if (!$this->isAuthorized($request)) {
            return response()->json(['ok' => false, 'message' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'variant_id' => 'required|integer|exists:product_variants,id',
            'qty' => 'required|integer|min:1|max:100',
            'reason' => 'nullable|string|max:100',
            'items' => 'nullable|array',
            'items.*' => 'string',
        ]);

        return DB::transaction(function () use ($validated) {
            $variant = ProductVariant::query()
                ->where('id', $validated['variant_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $restoredContent = null;
            if (!empty($validated['items'])) {
                $items = array_values(array_filter(array_map('strval', $validated['items']), fn ($s) => trim($s) !== ''));
                if (count($items) > 0) {
                    $hasNewline = collect($items)->contains(fn (string $s): bool => str_contains(str_replace("\r\n", "\n", $s), "\n"));
                    $restoredContent = $hasNewline ? implode("\n===\n", $items) : implode("\n", $items);
                }
            }

            StockContentService::restoreToVariant($variant, $restoredContent, (int) $validated['qty']);

            Log::info('Bot sync: stock restored', [
                'variant_id' => $variant->id,
                'qty' => $validated['qty'],
                'stock' => (int) $variant->fresh()->stock,
                'reason' => $validated['reason'] ?? null,
            ]);

            return response()->json([
                'ok' => true,
                'variant_id' => $variant->id,
                'stock' => (int) $variant->fresh()->stock,
            ]);
        });
    }

    private function isAuthorized(Request $request): bool
    {
        $expected = (string) config('bot.sync_token');
        if ($expected === '') {
            return false;
        }

        $provided = (string) ($request->header('X-Bot-Token') ?: $request->bearerToken() ?: '');

        return $provided !== '' && hash_equals($expected, $provided);
    }
}
