<?php

namespace Tests\Feature;

use App\Events\OrderPlaced;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\MidtransGateway;
use App\Services\ReceiptPrinter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class MidtransPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'midtrans.server_key' => 'SB-Mid-server-test',
            'midtrans.client_key' => 'SB-Mid-client-test',
            'midtrans.is_production' => false,
        ]);

        $receiptPrinter = Mockery::mock(ReceiptPrinter::class);
        $receiptPrinter->shouldReceive('print')->zeroOrMoreTimes()->andReturn(['driver' => 'pdf', 'path' => null]);
        $this->app->instance(ReceiptPrinter::class, $receiptPrinter);
    }

    public function test_checkout_creates_pending_order_and_reserves_stock(): void
    {
        $cashier = User::factory()->create(['role' => 'kasir']);
        $product = $this->createProduct(stock: 5);
        $this->mockSnapToken();

        $response = $this->actingAs($cashier)->postJson(route('kasir.midtrans.checkout'), [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ]);

        $response->assertCreated()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('snap_token', 'snap-token-test');

        $order = Order::query()->sole();
        $this->assertSame('pending', $order->status);
        $this->assertTrue($order->stock_reserved);
        $this->assertSame('Midtrans', $order->payment_method);
        $this->assertSame(3, $product->fresh()->stock);
    }

    public function test_settlement_completes_order_once_and_does_not_decrement_reserved_stock_twice(): void
    {
        Event::fake([OrderPlaced::class]);
        $cashier = User::factory()->create(['role' => 'kasir']);
        $product = $this->createProduct(stock: 5);
        $order = $this->createPendingOrder($cashier, $product, quantity: 2);
        $this->app->instance(MidtransGateway::class, new MidtransGateway);
        $printer = Mockery::mock(ReceiptPrinter::class);
        $printer->shouldReceive('print')->once()->andReturn(['driver' => 'pdf', 'path' => null]);
        $this->app->instance(ReceiptPrinter::class, $printer);
        $payload = $this->notificationPayload($order, 'settlement', '200');

        $this->postJson(route('midtrans.notification'), $payload)->assertOk();
        $this->postJson(route('midtrans.notification'), $payload)->assertOk();

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'completed',
            'gateway_status' => 'settlement',
            'stock_reserved' => false,
            'payment_amount' => 10000,
        ]);
        $this->assertSame(3, $product->fresh()->stock);
        Event::assertDispatchedTimes(OrderPlaced::class, 1);
    }

    public function test_failed_payment_releases_reserved_stock_once(): void
    {
        $cashier = User::factory()->create(['role' => 'kasir']);
        $product = $this->createProduct(stock: 5);
        $order = $this->createPendingOrder($cashier, $product, quantity: 2);
        $this->app->instance(MidtransGateway::class, new MidtransGateway);
        $payload = $this->notificationPayload($order, 'expire', '202');

        $this->postJson(route('midtrans.notification'), $payload)->assertOk();
        $this->postJson(route('midtrans.notification'), $payload)->assertOk();

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'cancelled',
            'gateway_status' => 'expire',
            'stock_reserved' => false,
        ]);
        $this->assertSame(5, $product->fresh()->stock);
    }

    public function test_capture_denied_by_fraud_detection_releases_reserved_stock(): void
    {
        $cashier = User::factory()->create(['role' => 'kasir']);
        $product = $this->createProduct(stock: 5);
        $order = $this->createPendingOrder($cashier, $product, quantity: 2);
        $this->app->instance(MidtransGateway::class, new MidtransGateway);
        $payload = $this->notificationPayload($order, 'capture', '202');
        $payload['fraud_status'] = 'deny';

        $this->postJson(route('midtrans.notification'), $payload)->assertOk();

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'cancelled',
            'gateway_status' => 'capture',
            'stock_reserved' => false,
        ]);
        $this->assertSame(5, $product->fresh()->stock);
    }

    public function test_invalid_notification_signature_is_rejected(): void
    {
        $response = $this->postJson(route('midtrans.notification'), [
            'order_id' => 'TRX-UNKNOWN',
            'status_code' => '200',
            'gross_amount' => '10000.00',
            'transaction_status' => 'settlement',
            'signature_key' => 'invalid',
        ]);

        $response->assertForbidden();
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_snap_checkout_button_is_available_when_client_key_is_configured(): void
    {
        config(['midtrans.client_key' => 'SB-Mid-client-test']);
        $cashier = User::factory()->create(['role' => 'kasir']);

        $this->actingAs($cashier)
            ->get(route('kasir.index'))
            ->assertOk()
            ->assertSee('id="midtransButton"', false)
            ->assertSee('app.sandbox.midtrans.com/snap/snap.js');
    }

    public function test_snap_failure_cancels_pending_order_and_restores_stock(): void
    {
        $cashier = User::factory()->create(['role' => 'kasir']);
        $product = $this->createProduct(stock: 5);
        $gateway = Mockery::mock(MidtransGateway::class);
        $gateway->shouldReceive('createSnapTransaction')->once()->andThrow(new RuntimeException('Midtrans unavailable'));
        $this->app->instance(MidtransGateway::class, $gateway);

        $this->actingAs($cashier)->postJson(route('kasir.midtrans.checkout'), [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
        ])->assertStatus(502);

        $this->assertDatabaseHas('orders', [
            'status' => 'cancelled',
            'gateway_status' => 'token_error',
            'stock_reserved' => false,
        ]);
        $this->assertSame(5, $product->fresh()->stock);
    }

    private function createPendingOrder(User $cashier, Product $product, int $quantity): Order
    {
        $this->mockSnapToken();

        $response = $this->actingAs($cashier)->postJson(route('kasir.midtrans.checkout'), [
            'items' => [['product_id' => $product->id, 'quantity' => $quantity]],
        ])->assertCreated();

        return Order::query()->findOrFail($response->json('order_id'));
    }

    private function mockSnapToken(): void
    {
        $gateway = Mockery::mock(MidtransGateway::class);
        $gateway->shouldReceive('createSnapTransaction')->once()->andReturn([
            'token' => 'snap-token-test',
            'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/token-test',
        ]);
        $this->app->instance(MidtransGateway::class, $gateway);
    }

    private function notificationPayload(Order $order, string $transactionStatus, string $statusCode): array
    {
        $grossAmount = number_format((float) $order->total, 2, '.', '');

        return [
            'order_id' => $order->order_number,
            'status_code' => $statusCode,
            'gross_amount' => $grossAmount,
            'transaction_status' => $transactionStatus,
            'transaction_id' => 'midtrans-transaction-test',
            'signature_key' => hash('sha512', $order->order_number.$statusCode.$grossAmount.config('midtrans.server_key')),
        ];
    }

    private function createProduct(int $stock): Product
    {
        $category = Category::create(['name' => 'Minuman', 'slug' => 'minuman']);

        return Product::create([
            'category_id' => $category->id,
            'name' => 'Air Mineral',
            'sku' => 'AIR-'.uniqid(),
            'price' => 5000,
            'stock' => $stock,
        ]);
    }
}