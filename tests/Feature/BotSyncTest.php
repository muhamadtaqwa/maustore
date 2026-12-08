<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BotSyncTest extends TestCase
{
    use RefreshDatabase;

    protected string $token = 'test-bot-sync-token-123';

    protected function setUp(): void
    {
        parent::setUp();
        config(['bot.sync_token' => $this->token]);
    }

    public function test_catalog_requires_valid_bot_token(): void
    {
        $this->getJson('/api/bot/catalog')->assertStatus(401);
        $this->getJson('/api/bot/catalog', ['X-Bot-Token' => 'wrong'])->assertStatus(401);
    }

    public function test_catalog_returns_products_and_variants(): void
    {
        $product = Product::create([
            'name' => 'Netflix Premium',
            'slug' => 'netflix-premium',
            'description' => 'Garansi 30 hari',
            'is_active' => true,
        ]);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => '1 Bulan Sharing',
            'duration' => '1 Bulan',
            'account_type' => 'Sharing',
            'price' => 25000,
            'stock' => 4,
            'delivery_type' => 'account',
            'delivery_content' => "a1@mail.com:p1\na2@mail.com:p2\na3@mail.com:p3\na4@mail.com:p4",
            'is_active' => true,
        ]);

        $res = $this->getJson('/api/bot/catalog', ['X-Bot-Token' => $this->token]);

        $res->assertStatus(200)
            ->assertJsonPath('ok', true)
            ->assertJsonPath('products.0.id', $product->id)
            ->assertJsonPath('products.0.variants.0.id', $variant->id)
            ->assertJsonPath('products.0.variants.0.stock', 4);

        $etag = $res->headers->get('ETag');
        $this->assertNotEmpty($etag);

        // Conditional request with same ETag should return 304 Not Modified
        $this->getJson('/api/bot/catalog', [
            'X-Bot-Token' => $this->token,
            'If-None-Match' => $etag,
        ])->assertStatus(304);
    }

    public function test_deduct_and_restore_stock_work_and_prevent_oversell(): void
    {
        $product = Product::create([
            'name' => 'CapCut Pro',
            'slug' => 'capcut-pro',
            'is_active' => true,
        ]);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => '7 Hari',
            'price' => 10000,
            'stock' => 3,
            'delivery_type' => 'account',
            'delivery_content' => 'akun@capcut.test:123',
            'is_active' => true,
        ]);

        // Deduct 2 -> remaining 1
        $this->postJson('/api/bot/stock/deduct', [
            'variant_id' => $variant->id,
            'qty' => 2,
            'reason' => 'tg_saldo_1',
        ], ['X-Bot-Token' => $this->token])
            ->assertStatus(200)
            ->assertJsonPath('stock', 1);

        // Deduct 2 when only 1 left -> 409 Conflict
        $this->postJson('/api/bot/stock/deduct', [
            'variant_id' => $variant->id,
            'qty' => 2,
            'reason' => 'tg_saldo_2',
        ], ['X-Bot-Token' => $this->token])
            ->assertStatus(409)
            ->assertJsonPath('stock', 1);

        // Restore 2 -> back to 3
        $this->postJson('/api/bot/stock/restore', [
            'variant_id' => $variant->id,
            'qty' => 2,
            'reason' => 'tg_qris_cancel_1',
        ], ['X-Bot-Token' => $this->token])
            ->assertStatus(200)
            ->assertJsonPath('stock', 3);
    }
}
