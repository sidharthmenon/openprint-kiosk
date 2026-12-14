<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\DocumentState;
use App\Livewire\Shop\OrderPage;
use App\Livewire\Shop\ShopPage;
use App\Models\Machine;
use App\Models\Order;
use App\Models\Printer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class CustomerOrderTest extends TestCase
{
    use RefreshDatabase;

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('Assignment 3.pdf', "%PDF-1.4\n%fake");
    }

    private function placeOrder(Machine $machine): Order
    {
        Livewire::test(ShopPage::class, ['machine' => $machine])
            ->call('addItem', 'Assignment 3.pdf', 10)
            ->set('uploads.0', $this->pdf())
            ->set('items.0.pageRange', '2-4,9')
            ->set('items.0.copies', 2)
            ->call('submit')
            ->assertHasNoErrors()
            ->assertRedirect();

        return Order::query()->with('documents')->sole();
    }

    public function test_an_order_stores_files_and_prices_the_selected_pages(): void
    {
        Storage::fake('minio');
        $machine = Machine::factory()->paired()->create();
        Printer::factory()->create(['machine_id' => $machine->id]);

        $order = $this->placeOrder($machine);
        $document = $order->documents->first();

        $this->assertSame(4 * 2 * 200, $order->total_paise);
        $this->assertSame(DocumentState::AwaitingPayment, $document->state);
        $this->assertSame(hash('sha256', "%PDF-1.4\n%fake"), $document->sha256);
        $this->assertNull($document->printer_name);
        Storage::disk('minio')->assertExists($document->path);
    }

    public function test_auto_paid_shops_release_orders_immediately(): void
    {
        Storage::fake('minio');
        $machine = Machine::factory()->paired()->create(['auto_paid' => true]);
        Printer::factory()->create(['machine_id' => $machine->id]);

        $order = $this->placeOrder($machine);

        $this->assertNotNull($order->paid_at);
        $this->assertSame(DocumentState::Ready, $order->documents->first()->state);
    }

    public function test_free_shops_hide_prices_and_print_at_once(): void
    {
        Storage::fake('minio');
        $machine = Machine::factory()->paired()->create(['free_printing' => true, 'pricing' => null]);
        Printer::factory()->create(['machine_id' => $machine->id]);
        $this->assertSame([], $machine->readinessMissing());

        Livewire::test(ShopPage::class, ['machine' => $machine])
            ->call('addItem', 'Assignment 3.pdf', 10)
            ->assertDontSee('Total')
            ->assertDontSee('Pay at the counter')
            ->assertDontSee('Place order');
        $order = $this->placeOrder($machine);

        $this->assertSame(0, $order->total_paise);
        $this->assertNotNull($order->paid_at);
        $this->assertSame(DocumentState::Ready, $order->documents->first()->state);
        Livewire::test(OrderPage::class, ['order' => $order])->assertSee($order->pickup_code)->assertDontSee('₹');
    }

    public function test_colour_jobs_are_routed_to_the_colour_printer(): void
    {
        Storage::fake('minio');
        $machine = Machine::factory()->paired()->create();
        Printer::factory()->create(['machine_id' => $machine->id, 'name' => 'Mono']);
        Printer::factory()->create(['machine_id' => $machine->id, 'name' => 'Colour A3', 'color' => true, 'number' => 2]);

        Livewire::test(ShopPage::class, ['machine' => $machine])
            ->call('addItem', 'photo.pdf', 1)
            ->set('uploads.0', $this->pdf())
            ->set('items.0.color', 'color')
            ->call('submit')
            ->assertHasNoErrors();

        $this->assertSame('Colour A3', Order::query()->sole()->documents->first()->printer_name);
    }

    public function test_files_that_are_not_pdf_or_images_are_refused(): void
    {
        Storage::fake('minio');
        $machine = Machine::factory()->paired()->create();
        Printer::factory()->create(['machine_id' => $machine->id]);

        Livewire::test(ShopPage::class, ['machine' => $machine])
            ->call('addItem', 'report.pdf', 1)
            ->set('uploads.0', UploadedFile::fake()->createWithContent('report.pdf', 'PK zip, really a docx'))
            ->call('submit')
            ->assertHasErrors('items');

        $this->assertSame(0, Order::query()->count());
    }

    public function test_only_the_ordering_session_can_track_an_order(): void
    {
        $order = Order::factory()->create();

        $this->get(route('order', $order))->assertNotFound();

        session()->push('print.orders', $order->id);
        Livewire::test(OrderPage::class, ['order' => $order])->assertSee($order->pickup_code);
    }

    public function test_pages_carry_the_public_socket_settings_but_never_the_secret(): void
    {
        config([
            'broadcasting.connections.pusher.key' => 'public-key',
            'broadcasting.connections.pusher.secret' => 'top-secret',
            'broadcasting.connections.pusher.options.cluster' => 'ap2',
            'broadcasting.connections.pusher.options.host' => 'api-ap2.pusher.com',
        ]);

        $page = $this->get('/s/'.Machine::factory()->create()->id)->assertOk();

        preg_match('/<meta name="pusher-config" content="([^"]*)"/', $page->getContent(), $meta);
        $settings = json_decode(html_entity_decode($meta[1]), true);
        $this->assertSame(['public-key', 'ap2', 'ws-ap2.pusher.com'], [$settings['key'], $settings['cluster'], $settings['host']]);
        $page->assertDontSee('top-secret');
    }
}
