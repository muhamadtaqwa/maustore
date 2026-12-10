<?php

namespace App\Services;

use App\Models\ProductVariant;

class StockContentService
{
    /**
     * Pecah delivery_content menjadi daftar unit stok serta mode pemisahannya.
     *
     * @return array{blocks: list<string>, mode: string}
     */
    public static function parseBlocks(?string $content, string $deliveryType = 'account'): array
    {
        $normalized = trim(str_replace("\r\n", "\n", (string) $content));
        if ($normalized === '') {
            return ['blocks' => [], 'mode' => 'empty'];
        }

        $rawLines = explode("\n", $normalized);
        $hasDelimiter = false;
        foreach ($rawLines as $line) {
            if (trim($line) === '===') {
                $hasDelimiter = true;
                break;
            }
        }

        if ($hasDelimiter) {
            $blocks = [];
            $current = [];
            foreach ($rawLines as $line) {
                if (trim($line) === '===') {
                    $block = trim(implode("\n", $current));
                    if ($block !== '') {
                        $blocks[] = $block;
                    }
                    $current = [];
                } else {
                    $current[] = $line;
                }
            }
            $last = trim(implode("\n", $current));
            if ($last !== '') {
                $blocks[] = $last;
            }

            return ['blocks' => $blocks, 'mode' => 'delimiter'];
        }

        if (strtolower($deliveryType) === 'link') {
            return ['blocks' => [$normalized], 'mode' => 'single'];
        }

        $lines = array_values(array_filter(
            array_map('trim', $rawLines),
            fn (string $line): bool => $line !== ''
        ));

        if (count($lines) <= 1) {
            return ['blocks' => [$normalized], 'mode' => 'single'];
        }

        return ['blocks' => $lines, 'mode' => 'lines'];
    }

    /**
     * Ambil unit konten untuk sejumlah $qty dan kurangi stok varian secara atomik.
     * Pemanggil wajib menjalankan fungsi ini di dalam DB::transaction dengan lockForUpdate().
     */
    public static function consumeFromVariant(ProductVariant $variant, int $qty): string
    {
        $qty = max(1, $qty);
        $stockBefore = (int) $variant->stock;
        $newStock = max(0, $stockBefore - $qty);

        $parsed = self::parseBlocks($variant->delivery_content, (string) $variant->delivery_type);
        $blocks = $parsed['blocks'];
        $mode = $parsed['mode'];

        if (count($blocks) === 0) {
            $variant->update(['stock' => $newStock]);
            return '';
        }

        // Hanya 1 konten/link bersama: jangan hapus kontennya, cukup kurangi angka stok
        if (count($blocks) === 1) {
            $variant->update(['stock' => $newStock]);
            return $blocks[0];
        }

        // Ambil unit paling atas (FIFO)
        $takeCount = min($qty, count($blocks));
        $taken = array_splice($blocks, 0, $takeCount);

        // Jika masih ada sisa stok padahal baris habis (mis. stok > jumlah baris), pakai item terakhir untuk sisa
        while (count($taken) < $qty) {
            $taken[] = $taken[count($taken) - 1];
        }

        $newContent = self::serializeBlocks($blocks, $mode);

        $variant->update([
            'stock' => $newStock,
            'delivery_content' => $newContent,
        ]);

        return count($taken) === 1
            ? $taken[0]
            : implode("\n===\n", $taken);
    }

    /**
     * Kembalikan unit konten & angka stok ke varian (saat order kedaluwarsa atau dibatalkan).
     * Pemanggil wajib menjalankan fungsi ini di dalam DB::transaction dengan lockForUpdate().
     */
    public static function restoreToVariant(ProductVariant $variant, ?string $restoredContent, int $qty): void
    {
        $qty = max(1, $qty);
        $variant->increment('stock', $qty);

        $restoredRaw = trim(str_replace("\r\n", "\n", (string) $restoredContent));
        if ($restoredRaw === '' || strtolower((string) $variant->delivery_type) === 'link') {
            return;
        }

        $restoredParsed = self::parseBlocks($restoredRaw, (string) $variant->delivery_type);
        $restoredBlocks = $restoredParsed['blocks'];
        if (count($restoredBlocks) === 0) {
            return;
        }

        $currentRaw = trim(str_replace("\r\n", "\n", (string) $variant->delivery_content));
        if ($currentRaw === '') {
            $mode = (count($restoredBlocks) === 1 && str_contains($restoredBlocks[0], "\n"))
                ? 'delimiter'
                : ($restoredParsed['mode'] === 'delimiter' ? 'delimiter' : 'lines');

            $variant->update([
                'delivery_content' => self::serializeBlocks($restoredBlocks, $mode),
            ]);
            return;
        }

        $currentParsed = self::parseBlocks($currentRaw, (string) $variant->delivery_type);
        $currentBlocks = $currentParsed['blocks'];

        // Konten bersama (shared): jangan duplikasi jika sudah sama persis
        if (count($currentBlocks) === 1 && count($restoredBlocks) === 1 && $currentBlocks[0] === $restoredBlocks[0]) {
            return;
        }

        $merged = array_merge($restoredBlocks, $currentBlocks);
        $hasMultiLineBlock = collect($merged)->contains(fn (string $b): bool => str_contains($b, "\n"));
        $mode = ($currentParsed['mode'] === 'delimiter' || $restoredParsed['mode'] === 'delimiter' || $hasMultiLineBlock)
            ? 'delimiter'
            : 'lines';

        $variant->update([
            'delivery_content' => self::serializeBlocks($merged, $mode),
        ]);
    }

    /**
     * @param list<string> $blocks
     */
    private static function serializeBlocks(array $blocks, string $mode): string
    {
        if (count($blocks) === 0) {
            return '';
        }

        if ($mode === 'delimiter') {
            if (count($blocks) === 1 && str_contains($blocks[0], "\n")) {
                return $blocks[0] . "\n===";
            }
            return implode("\n===\n", $blocks);
        }

        return implode("\n", $blocks);
    }
}
