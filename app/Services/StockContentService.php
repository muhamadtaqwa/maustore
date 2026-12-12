<?php

namespace App\Services;

use App\Models\ProductVariant;

class StockContentService
{
    /**
     * Pecah delivery_content menjadi daftar unit stok serta mode pemisahannya.
     *
     * Aturan:
     * - Jika ada baris pemisah "===" -> dipecah menjadi beberapa blok (1 blok = 1 unit stok).
     * - Jika TIDAK ada "===" -> seluruh teks dianggap 1 unit utuh (aman untuk kartu akun multi-baris & link).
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

        return ['blocks' => [$normalized], 'mode' => 'single'];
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

        // Mode single (tanpa ===): seluruh isi adalah 1 template utuh -> tidak dihapus dari varian
        if ($mode !== 'delimiter') {
            $variant->update(['stock' => $newStock]);
            return $blocks[0];
        }

        // Mode delimiter (===): ambil unit paling atas (FIFO) dan perbarui sisa blok
        $takeCount = min($qty, count($blocks));
        $taken = array_splice($blocks, 0, $takeCount);

        while (count($taken) < $qty) {
            $taken[] = $taken[count($taken) - 1];
        }

        $newContent = self::serializeDelimiterBlocks($blocks);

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
            $variant->update([
                'delivery_content' => self::serializeDelimiterBlocks($restoredBlocks),
            ]);
            return;
        }

        $currentParsed = self::parseBlocks($currentRaw, (string) $variant->delivery_type);
        $currentBlocks = $currentParsed['blocks'];

        // Template bersama (tanpa ===): jangan duplikasi jika isinya masih sama
        if ($currentParsed['mode'] !== 'delimiter' && count($restoredBlocks) === 1 && $currentBlocks[0] === $restoredBlocks[0]) {
            return;
        }

        // Hanya gabungkan kembali jika varian memang memakai mode delimiter (===)
        if ($currentParsed['mode'] === 'delimiter' || $restoredParsed['mode'] === 'delimiter') {
            $merged = array_merge($restoredBlocks, $currentBlocks);
            $variant->update([
                'delivery_content' => self::serializeDelimiterBlocks($merged),
            ]);
        }
    }

    /**
     * @param list<string> $blocks
     */
    private static function serializeDelimiterBlocks(array $blocks): string
    {
        if (count($blocks) === 0) {
            return '';
        }

        if (count($blocks) === 1) {
            // Pertahankan penanda === agar unit terakhir tetap diperlakukan sebagai 1 blok yang bisa habis
            return $blocks[0] . "\n===";
        }

        return implode("\n===\n", $blocks);
    }
}
