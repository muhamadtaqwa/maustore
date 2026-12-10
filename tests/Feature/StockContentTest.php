<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockContentTest extends TestCase
{
    use RefreshDatabase;

    public function test_web_checkout_consumes_one_line_per_order_and_expire_restores_it(): void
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
            'stock' => 3,
            'delivery_type' => 'account',
            'delivery_content' => "a1@mail.com:p1\na2@mail.com:p2\na3@mail.com:p3",
            'is_active' => true,
        ]);

        // Buyer 1 buys -> gets a1, remaining a2\na3
        $this->post('/checkout', [
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'phone' => '08111111111',
        ])->assertRedirect();

        $variant->refresh();
        $this->assertSame(2, $variant->stock);
        $this->assertSame("a2@mail.com:p2\na3@mail.com:p3", $variant->delivery_content);

        $order1 = Order::latest('id')->first();
        $this->assertSame('a1@mail.com:p1', $order1->items()->first()->delivery_content);

        // Buyer 2 buys -> gets a2, remaining a3
        $this->post('/checkout', [
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'phone' => '08222222222',
        ])->assertRedirect();

        $variant->refresh();
        $this->assertSame(1, $variant->stock);
        $this->assertSame('a3@mail.com:p3', $variant->delivery_content);

        $order2 = Order::latest('id')->first();
        $this->assertSame('a2@mail.com:p2', $order2->items()->first()->delivery_content);

        // Expire order 1 -> restores stock to 2 and puts a1 back
        $order1->update(['expired_at' => now()->subMinute()]);
        $this->artisan('orders:expire')->assertSuccessful();

        $variant->refresh();
        $this->assertSame(2, $variant->stock);
        $this->assertSame("a1@mail.com:p1\na3@mail.com:p3", $variant->delivery_content);
    }

    public function test_shared_link_and_single_account_are_not_deleted_on_checkout_or_duplicated_on_expire(): void
    {
        $product = Product::create([
            'name' => 'Canva Pro',
            'slug' => 'canva-pro',
            'is_active' => true,
        ]);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => 'Invite',
            'price' => 10000,
            'stock' => 5,
            'delivery_type' => 'link',
            'delivery_content' => 'https://canva.com/invite/xyz',
            'is_active' => true,
        ]);

        $this->post('/checkout', [
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'phone' => '08123456789',
        ])->assertRedirect();

        $variant->refresh();
        $this->assertSame(4, $variant->stock);
        $this->assertSame('https://canva.com/invite/xyz', $variant->delivery_content);

        $order = Order::latest('id')->first();
        $order->update(['expired_at' => now()->subMinute()]);
        $this->artisan('orders:expire')->assertSuccessful();

        $variant->refresh();
        $this->assertSame(5, $variant->stock);
        $this->assertSame('https://canva.com/invite/xyz', $variant->delivery_content);
    }

    public function test_delimiter_multiline_blocks_preserve_block_integrity(): void
    {
        $product = Product::create([
            'name' => 'CapCut Private',
            'slug' => 'capcut-private',
            'is_active' => true,
        ]);

        $variant = ProductVariant::create([
            'product_id' => $product->id,
            'name' => '7 Hari',
            'price' => 15000,
            'stock' => 2,
            'delivery_type' => 'account',
            'delivery_content' => "Email: c1@mail.com\nPass: p1\n===\nEmail: c2@mail.com\nPass: p2",
            'is_active' => true,
        ]);

        $this->post('/checkout', [
            'product_id' => $product->id,
            'variant_id' => $variant->id,
            'phone' => '08133333333',
        ])->assertRedirect();

        $variant->refresh();
        $this->assertSame(1, $variant->stock);
        // Trailing === keeps multi-line block intact for bot sync
        $this->assertSame("Email: c2@mail.com\nPass: p2\n===", $variant->delivery_content);

        $order = Order::latest('id')->first();
        $this->assertSame("Email: c1@mail.com\nPass: p1", $order->items()->first()->delivery_content);
    }

    public function test_bot_deduct_and_restore_sync_content_lines(): void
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
            'delivery_content' => "s1@mail.com:p1\ns2@mail.com:p2",
            'is_active' => true,
        ]);

        // Bot deducts 1 -> gets s1, web retains s2
        $this->postJson('/api/bot/stock/deduct', [
            'variant_id' => $variant->id,
            'qty' => 1,
            'reason' => 'tg_qris_1',
        ], ['X-Bot-Token' => 'test-token'])
            ->assertStatus(200)
            ->assertJsonPath('stock', 1)
            ->assertJsonPath('consumed', 's1@mail.com:p1');

        $variant->refresh();
        $this->assertSame('s2@mail.com:p2', $variant->delivery_content);

        // Bot restores s1 -> back to 2 lines
        $this->postJson('/api/bot/stock/restore', [
            'variant_id' => $variant->id,
            'qty' => 1,
            'items' => ['s1@mail.com:p1'],
            'reason' => 'tg_qris_cancel_1',
        ], ['X-Bot-Token' => 'test-token'])
            ->assertStatus(200)
            ->assertJsonPath('stock', 2);

        $variant->refresh();
        $this->assertSame("s1@mail.com:p1\ns2@mail.com:p2", $variant->delivery_content);
    }
}
