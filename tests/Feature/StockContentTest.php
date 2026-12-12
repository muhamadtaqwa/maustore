<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockContentTest extends TestCase
{
    use RefreshDatabase;

    public function test_delimiter_blocks_consume_one_per_order_and_expire_restores_them(): void
    {
        $product = Product::create([
            'name' => 'Netflix Private',
            'slug' => 'netflix-private',
            'is_active' => true,
        ]);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => '1 Bulan',
            'price' => 30000,
            'stock' => 2,
            'delivery_type' => 'account',
            'delivery_content' => "Email: c1@mail.com\nPass: p1\n===\nEmail: c2@mail.com\nPass: p2",
            'is_active' => true,
        ]);

        // Buyer 1 buys -> gets block 1, remaining block 2 with trailing ===
        $this->post('/checkout', [
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'phone' => '08111111111',
        ])->assertRedirect();

        $variant->refresh();
        $this->assertSame(1, $variant->stock);
        $this->assertSame("Email: c2@mail.com\nPass: p2\n===", $variant->delivery_content);

        $order1 = Order::latest('id')->first();
        $this->assertSame("Email: c1@mail.com\nPass: p1", $order1->items()->first()->delivery_content);

        // Buyer 2 buys -> gets block 2, remaining becomes empty
        $this->post('/checkout', [
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'phone' => '08222222222',
        ])->assertRedirect();

        $variant->refresh();
        $this->assertSame(0, $variant->stock);
        $this->assertSame('', $variant->delivery_content);

        $order2 = Order::latest('id')->first();
        $this->assertSame("Email: c2@mail.com\nPass: p2", $order2->items()->first()->delivery_content);

        // Expire order 1 -> restores stock to 1 and puts block 1 back
        $order1->update(['expired_at' => now()->subMinute()]);
        $this->artisan('orders:expire')->assertSuccessful();

        $variant->refresh();
        $this->assertSame(1, $variant->stock);
        $this->assertSame("Email: c1@mail.com\nPass: p1\n===", $variant->delivery_content);
    }

    public function test_multiline_account_card_without_delimiter_stays_intact_on_checkout_and_expire(): void
    {
        $product = Product::create([
            'name' => 'Alight Motion',
            'slug' => 'alight-motion',
            'is_active' => true,
        ]);

        $card = "ALIGHTMOTION PRIVATE 1 TAHUN\nGaransi 6 bulan\nEmail: am@mail.com\nPassword: secret";

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => '1 Tahun',
            'price' => 15000,
            'stock' => 2,
            'delivery_type' => 'account',
            'delivery_content' => $card,
            'is_active' => true,
        ]);

        $this->post('/checkout', [
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'phone' => '08123456789',
        ])->assertRedirect();

        $variant->refresh();
        $this->assertSame(1, $variant->stock);
        $this->assertSame($card, $variant->delivery_content);

        $order = Order::latest('id')->first();
        $this->assertSame($card, $order->items()->first()->delivery_content);

        $order->update(['expired_at' => now()->subMinute()]);
        $this->artisan('orders:expire')->assertSuccessful();

        $variant->refresh();
        $this->assertSame(2, $variant->stock);
        $this->assertSame($card, $variant->delivery_content);
    }

    public function test_bot_deduct_and_restore_sync_delimiter_blocks(): void
    {
        config(['bot.sync_token' => 'test-token']);

        $product = Product::create([
            'name' => 'Spotify',
            'slug' => 'spotify',
            'is_active' => true,
        ]);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => '1 Bulan',
            'price' => 20000,
            'stock' => 2,
            'delivery_type' => 'account',
            'delivery_content' => "s1@mail.com:p1\n===\ns2@mail.com:p2",
            'is_active' => true,
        ]);

        // Bot deducts 1 -> gets s1, web retains s2 with ===
        $this->postJson('/api/bot/stock/deduct', [
            'variant_id' => $variant->id,
            'qty' => 1,
            'reason' => 'tg_qris_1',
        ], ['X-Bot-Token' => 'test-token'])
            ->assertStatus(200)
            ->assertJsonPath('stock', 1)
            ->assertJsonPath('consumed', 's1@mail.com:p1');

        $variant->refresh();
        $this->assertSame("s2@mail.com:p2\n===", $variant->delivery_content);

        // Bot restores s1 -> back to 2 blocks
        $this->postJson('/api/bot/stock/restore', [
            'variant_id' => $variant->id,
            'qty' => 1,
            'items' => ['s1@mail.com:p1'],
            'reason' => 'tg_qris_cancel_1',
        ], ['X-Bot-Token' => 'test-token'])
            ->assertStatus(200)
            ->assertJsonPath('stock', 2);

        $variant->refresh();
        $this->assertSame("s1@mail.com:p1\n===\ns2@mail.com:p2", $variant->delivery_content);
    }
}
