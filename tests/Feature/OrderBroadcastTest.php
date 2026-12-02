<?php

namespace Tests\Feature;

use App\Events\OrderPlaced;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\ReceiptPrinter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Mockery;
use Tests\TestCase;

class OrderBroadcastTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $receiptPrinter = Mockery::mock(ReceiptPrinter::class);
        $receiptPrinter->shouldReceive('print')->andReturn(['driver' => 'pdf', 'path' => null]);
        $this->app->instance(ReceiptPrinter::class, $receiptPrinter);
    }

    public function test_cashier_order_is_persisted_and_broadcast(): void
    {
        Event::fake([OrderPlaced::class]);
        $receiptPrinter = Mockery::mock(ReceiptPrinter::class);
        $receiptPrinter->shouldReceive('print')
            ->once()
            ->with(Mockery::on(fn (Order $order): bool => $order->exists && $order->status === 'completed'))
            ->andReturn(['driver' => 'pdf', 'path' => 'receipt.pdf']);
        $this->app->instance(ReceiptPrinter::class, $receiptPrinter);
        $cashier = User::factory()->create(['role' => 'kasir']);
        $product = $this->createProduct(stock: 8);

        $response = $this->actingAs($cashier)->postJson(route('kasir.transaksi.store'), [
            'status' => 'completed',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 2],
            ],
            'payment_amount' => 15000,
        ]);

        $order = Order::query()->sole();

        $response
            ->assertCreated()
            ->assertJson([
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'status' => 'completed',
                'total' => 10000,
                'receipt_printed' => true,
                'receipt_driver' => 'pdf',
            ]);

        $this->assertDatabaseHas('order_items', [
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'price' => 5000,
            'quantity' => 2,
            'subtotal' => 10000,
        ]);
        $this->assertSame($cashier->id, $order->user_id);
        $this->assertSame(6, $product->fresh()->stock);
        Event::assertDispatched(OrderPlaced::class, function (OrderPlaced $event) use ($order, $cashier): bool {
            return $event->order->is($order)
                && $event->user->is($cashier)
                && $event->broadcastOn()->name === 'private-user.'.$cashier->id
                && $event->broadcastWith() === [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'total' => 10000,
                    'user_name' => $cashier->name,
                ];
        });
    }

    public function test_file_connector_generates_backend_escpos_output(): void
    {
        $cashier = User::factory()->create(['role' => 'kasir']);
        $product = $this->createProduct();
        $order = Order::create([
            'user_id' => $cashier->id,
            'order_number' => 'TRX-20261110-000001',
            'subtotal' => 5000,
            'total' => 5000,
            'payment_amount' => 5000,
            'status' => 'completed',
        ]);
        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'price' => $product->price,
            'quantity' => 1,
            'subtotal' => $product->price,
        ]);
        $directory = storage_path('framework/testing/receipts-'.uniqid());
        config(['receipt.driver' => 'file', 'receipt.directory' => $directory]);

        try {
            $result = (new ReceiptPrinter)->print($order);

            $this->assertSame('file', $result['driver']);
            $this->assertFileExists($result['path']);
            $this->assertGreaterThan(0, filesize($result['path']));

            config(['receipt.driver' => 'pdf']);
            $pdfResult = (new ReceiptPrinter)->print($order);

            $this->assertSame('pdf', $pdfResult['driver']);
            $this->assertFileExists($pdfResult['path']);
            $this->assertStringStartsWith('%PDF-', file_get_contents($pdfResult['path']));
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_receipt_route_streams_a_backend_pdf_for_the_order_owner(): void
    {
        $cashier = User::factory()->create(['role' => 'kasir']);
        $product = $this->createProduct();
        $order = Order::create([
            'user_id' => $cashier->id,
            'order_number' => 'TRX-20261110-000002',
            'subtotal' => 5000,
            'total' => 5000,
            'payment_amount' => 5000,
            'status' => 'completed',
        ]);
        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'price' => $product->price,
            'quantity' => 1,
            'subtotal' => $product->price,
        ]);
        $directory = storage_path('framework/testing/receipt-route-'.uniqid());
        config(['receipt.directory' => $directory]);
        $this->app->instance(ReceiptPrinter::class, new ReceiptPrinter);

        try {
            $this->actingAs($cashier)
                ->get(route('kasir.transaksi.receipt', $order))
                ->assertOk()
                ->assertHeader('content-type', 'application/pdf');
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_held_transaction_is_saved_without_stock_change_or_broadcast(): void
    {
        Event::fake([OrderPlaced::class]);
        $cashier = User::factory()->create(['role' => 'kasir']);
        $product = $this->createProduct(stock: 1);

        $response = $this->actingAs($cashier)->postJson(route('kasir.transaksi.store'), [
            'status' => 'held',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 3],
            ],
        ]);

        $response->assertCreated()->assertJsonPath('status', 'held');
        $this->assertDatabaseHas('orders', ['status' => 'held', 'total' => 15000]);
        $this->assertDatabaseCount('order_items', 1);
        $this->assertSame(1, $product->fresh()->stock);
        Event::assertNotDispatched(OrderPlaced::class);
    }

    public function test_cashier_pos_page_renders_search_payment_and_held_order_controls(): void
    {
        $cashier = User::factory()->create(['role' => 'kasir']);
        $this->createProduct();

        $this->actingAs($cashier)
            ->get(route('kasir.index'))
            ->assertOk()
            ->assertSee('id="searchProduct"', false)
            ->assertSee('data-payment-method="QRIS"', false)
            ->assertSee('data-quick-amount="exact"', false)
            ->assertSee('id="heldOrders"', false)
            ->assertSee('kasir.js');
    }

    public function test_order_total_is_recalculated_with_discounts_tax_and_other_fees(): void
    {
        Event::fake([OrderPlaced::class]);
        $cashier = User::factory()->create(['role' => 'kasir']);
        $product = $this->createProduct();

        $response = $this->actingAs($cashier)->postJson(route('kasir.transaksi.store'), [
            'status' => 'completed',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_amount' => 10000,
            'discount_percent' => 10,
            'discount_amount' => 500,
            'tax' => 300,
            'other_fee' => 200,
            'payment_method' => 'QRIS',
            'customer_type' => 'Pelanggan Member',
            'customer_contact' => '08123456789',
        ]);

        $response->assertCreated()->assertJsonPath('total', 9000)->assertJsonPath('change_amount', 1000);
        $this->assertDatabaseHas('orders', [
            'subtotal' => 10000,
            'discount_percent' => 10,
            'discount_amount' => 500,
            'tax' => 300,
            'other_fee' => 200,
            'payment_method' => 'QRIS',
            'customer_type' => 'Pelanggan Member',
            'customer_contact' => '08123456789',
            'total' => 9000,
        ]);
    }

    public function test_held_order_can_be_resumed_and_completed_without_creating_a_second_order(): void
    {
        Event::fake([OrderPlaced::class]);
        $cashier = User::factory()->create(['role' => 'kasir']);
        $product = $this->createProduct(stock: 5);
        $held = $this->actingAs($cashier)->postJson(route('kasir.transaksi.store'), [
            'status' => 'held',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertCreated()->json();

        $this->actingAs($cashier)->postJson(route('kasir.transaksi.store'), [
            'order_id' => $held['order_id'],
            'status' => 'completed',
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'payment_amount' => 10000,
        ])->assertCreated()->assertJsonPath('status', 'completed');

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseHas('orders', ['id' => $held['order_id'], 'status' => 'completed']);
        $this->assertSame(3, $product->fresh()->stock);
        Event::assertDispatched(OrderPlaced::class);
    }

    public function test_cashier_dashboard_opens_the_pos_transaction_page(): void
    {
        $cashier = User::factory()->create(['role' => 'kasir']);

        $response = $this->actingAs($cashier)->get(route('kasir.dashboard'));

        $response
            ->assertOk()
            ->assertSee('id="searchProduct"', false)
            ->assertSee('kasir\\/transaksi', false)
            ->assertSee('data-payment-method="Tunai"', false)
            ->assertSee('id="heldOrders"', false)
            ->assertSee('id="kasirStatus"', false);
    }

    public function test_completed_transaction_requires_sufficient_payment(): void
    {
        Event::fake([OrderPlaced::class]);
        $cashier = User::factory()->create(['role' => 'kasir']);
        $product = $this->createProduct();

        $response = $this->actingAs($cashier)->postJson(route('kasir.transaksi.store'), [
            'status' => 'completed',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
            'payment_amount' => 4999,
        ]);

        $response->assertUnprocessable()->assertJsonValidationErrors('payment_amount');
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(10, $product->fresh()->stock);
        Event::assertNotDispatched(OrderPlaced::class);
    }

    public function test_printer_failure_does_not_undo_a_completed_sale(): void
    {
        Event::fake([OrderPlaced::class]);
        $receiptPrinter = Mockery::mock(ReceiptPrinter::class);
        $receiptPrinter->shouldReceive('print')->once()->andThrow(new \RuntimeException('Printer unavailable'));
        $this->app->instance(ReceiptPrinter::class, $receiptPrinter);
        $cashier = User::factory()->create(['role' => 'kasir']);
        $product = $this->createProduct();

        $response = $this->actingAs($cashier)->postJson(route('kasir.transaksi.store'), [
            'status' => 'completed',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_amount' => 5000,
        ]);

        $response->assertCreated()->assertJsonPath('receipt_printed', false);
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame(9, $product->fresh()->stock);
        Event::assertDispatched(OrderPlaced::class);
    }

    private function createProduct(int $stock = 10): Product
    {
        $category = Category::create([
            'name' => 'Minuman',
            'slug' => 'minuman',
        ]);

        return Product::create([
            'category_id' => $category->id,
            'name' => 'Air Mineral',
            'sku' => 'AIR-001',
            'price' => 5000,
            'stock' => $stock,
        ]);
    }
}
