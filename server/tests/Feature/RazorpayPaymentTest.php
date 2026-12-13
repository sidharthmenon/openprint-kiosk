<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\DocumentState;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentMode;
use App\Events\ShopChanged;
use App\Livewire\Shop\OrderPage;
use App\Livewire\Shop\ShopPage;
use App\Models\Document;
use App\Models\Machine;
use App\Models\Order;
use App\Models\Printer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\TestCase;

class RazorpayPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.razorpay' => ['key_id' => 'rzp_test_key', 'key_secret' => 'key-secret', 'webhook_secret' => 'hook-secret']]);
        Storage::fake('minio');
    }

    private function shop(PaymentMode $mode, array $attributes = []): Machine
    {
        $machine = Machine::factory()->create(['open' => true, 'payment_mode' => $mode, ...$attributes]);
        Printer::factory()->create(['machine_id' => $machine->id]);

        return $machine;
    }

    private function placeOrder(Machine $machine, ?string $choice = null): Order
    {
        $page = Livewire::test(ShopPage::class, ['machine' => $machine])
            ->call('addItem', 'Notes.pdf', 3)
            ->set('uploads.0', UploadedFile::fake()->createWithContent('Notes.pdf', "%PDF-1.4\n%fake"));

        if ($choice !== null) {
            $page->set('paymentMethod', $choice);
        }

        $page->call('submit')->assertHasNoErrors()->assertRedirect();

        return Order::query()->with('documents')->orderByDesc('id')->first(); // UUIDv7: newest last
    }

    private function onlineOrder(OrderStatus $status = OrderStatus::AwaitingPayment): Order
    {
        $order = Order::factory()->for($this->shop(PaymentMode::Online), 'machine')->create([
            'status' => $status, 'payment_method' => PaymentMethod::Online, 'razorpay_order_id' => 'order_TEST123', 'total_paise' => 600,
        ]);
        Document::factory()->for($order)->create();

        return $order;
    }

    private function webhook(array $payload, ?string $signature = null): TestResponse
    {
        $body = json_encode($payload);

        return $this->call('POST', '/api/razorpay/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => $signature ?? hash_hmac('sha256', $body, 'hook-secret'),
        ], $body);
    }

    private function orderPaid(string $paymentId = 'pay_HOOK1', int $amount = 600): array
    {
        return ['event' => 'order.paid', 'payload' => [
            'order' => ['entity' => ['id' => 'order_TEST123', 'amount_paid' => $amount]],
            'payment' => ['entity' => ['id' => $paymentId, 'amount' => $amount, 'status' => 'captured']],
        ]];
    }

    public function test_online_orders_wait_for_payment_without_bothering_the_shop(): void
    {
        Event::fake([ShopChanged::class]);
        $machine = $this->shop(PaymentMode::Online);

        Livewire::test(ShopPage::class, ['machine' => $machine])->call('addItem', 'Notes.pdf', 3)->assertSee('Pay ₹');
        $order = $this->placeOrder($machine);

        $this->assertSame(OrderStatus::AwaitingPayment, $order->status);
        $this->assertSame(PaymentMethod::Online, $order->payment_method);
        Event::assertNotDispatched(ShopChanged::class);
    }

    public function test_start_payment_creates_the_razorpay_order_once(): void
    {
        Http::fake(['api.razorpay.com/v1/orders' => Http::response(['id' => 'order_NEW1', 'status' => 'created'])]);
        $order = $this->placeOrder($this->shop(PaymentMode::Online));

        $page = Livewire::test(OrderPage::class, ['order' => $order])
            ->call('startPayment')
            ->assertReturned(fn (array $options): bool => $options['order_id'] === 'order_NEW1'
                && $options['key'] === 'rzp_test_key' && $options['amount'] === $order->total_paise);
        $page->call('startPayment');

        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request['amount'] === $order->total_paise
            && $request['currency'] === 'INR' && $request['receipt'] === $order->id);
        $this->assertSame('order_NEW1', $order->refresh()->razorpay_order_id);
    }

    public function test_razorpay_being_down_shows_a_retry_message(): void
    {
        Http::fake(['api.razorpay.com/*' => Http::response(['error' => ['description' => 'down']], 500)]);
        $order = $this->placeOrder($this->shop(PaymentMode::Online));

        Livewire::test(OrderPage::class, ['order' => $order])
            ->call('startPayment')
            ->assertReturned([])
            ->assertSee('Online payment is unavailable right now');
        $this->assertNull($order->refresh()->razorpay_order_id);
    }

    public function test_a_verified_checkout_payment_releases_the_order(): void
    {
        $order = $this->onlineOrder();
        session()->push('print.orders', $order->id);
        $signature = hash_hmac('sha256', 'order_TEST123|pay_ABC', 'key-secret');

        Livewire::test(OrderPage::class, ['order' => $order])->call('confirmPayment', 'pay_ABC', 'order_TEST123', $signature);

        $order->refresh();
        $this->assertSame(OrderStatus::Paid, $order->status);
        $this->assertSame('pay_ABC', $order->razorpay_payment_id);
        $this->assertSame(DocumentState::Ready, $order->documents->first()->state);
    }

    public function test_a_forged_checkout_payment_changes_nothing(): void
    {
        $order = $this->onlineOrder();
        session()->push('print.orders', $order->id);
        $otherOrdersSignature = hash_hmac('sha256', 'order_OTHER|pay_ABC', 'key-secret');

        Livewire::test(OrderPage::class, ['order' => $order])
            ->call('confirmPayment', 'pay_ABC', 'order_TEST123', 'not-a-signature')
            ->call('confirmPayment', 'pay_ABC', 'order_OTHER', $otherOrdersSignature)
            ->assertSee('could not verify this payment');

        $this->assertSame(OrderStatus::AwaitingPayment, $order->refresh()->status);
        $this->assertNull($order->razorpay_payment_id);
    }

    public function test_the_webhook_releases_a_paid_order_once(): void
    {
        Event::fake([ShopChanged::class]);
        $order = $this->onlineOrder();

        $this->webhook($this->orderPaid())->assertSuccessful();
        $this->webhook($this->orderPaid())->assertSuccessful();

        $order->refresh();
        $this->assertSame(OrderStatus::Paid, $order->status);
        $this->assertSame('pay_HOOK1', $order->razorpay_payment_id);
        Event::assertDispatchedTimes(ShopChanged::class, 1);
    }

    public function test_the_webhook_refuses_a_bad_signature_and_ignores_a_wrong_amount(): void
    {
        $order = $this->onlineOrder();

        $this->webhook($this->orderPaid(), 'forged')->assertStatus(400);
        $this->webhook($this->orderPaid(amount: 100))->assertSuccessful();
        $this->webhook(['event' => 'payment.authorized', 'payload' => []])->assertSuccessful();

        $this->assertSame(OrderStatus::AwaitingPayment, $order->refresh()->status);
        $this->assertNull($order->razorpay_payment_id);
    }

    public function test_a_payment_for_a_cancelled_order_is_kept_for_a_refund(): void
    {
        $order = $this->onlineOrder(OrderStatus::Cancelled);

        $this->webhook($this->orderPaid())->assertSuccessful();

        $order->refresh();
        $this->assertSame(OrderStatus::Cancelled, $order->status);
        $this->assertSame('pay_HOOK1', $order->razorpay_payment_id);
    }

    public function test_online_shops_need_razorpay_keys_before_opening(): void
    {
        $machine = $this->shop(PaymentMode::Online);
        $this->assertNotContains('payments', $machine->readinessMissing());

        config(['services.razorpay.key_secret' => null]);

        $this->assertContains('payments', $machine->readinessMissing());
        $this->assertNotContains('payments', $this->shop(PaymentMode::Counter)->readinessMissing());
    }

    public function test_customers_choose_how_to_pay_where_the_shop_allows_it(): void
    {
        $counter = $this->placeOrder($this->shop(PaymentMode::Choice), 'counter');
        $online = $this->placeOrder($this->shop(PaymentMode::Choice), 'online');
        $autoPaid = $this->placeOrder($this->shop(PaymentMode::Choice, ['auto_paid' => true]), 'counter');
        $forced = $this->placeOrder($this->shop(PaymentMode::Counter), 'online');

        $this->assertSame(PaymentMethod::Counter, $counter->payment_method);
        $this->assertSame(OrderStatus::AwaitingPayment, $counter->status);
        $this->assertSame(PaymentMethod::Online, $online->payment_method);
        $this->assertSame(OrderStatus::Paid, $autoPaid->status);
        $this->assertSame(PaymentMethod::Counter, $forced->payment_method);
    }
}
