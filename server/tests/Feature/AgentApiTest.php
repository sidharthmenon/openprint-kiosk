<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\DocumentState;
use App\Enums\OrderStatus;
use App\Events\ShopChanged;
use App\Jobs\DeleteDocumentFile;
use App\Models\Document;
use App\Models\Machine;
use App\Models\Order;
use App\Models\Printer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AgentApiTest extends TestCase
{
    use RefreshDatabase;

    private Machine $machine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->machine = Machine::factory()->paired()->create();
    }

    private function agent(string $method, string $uri, array $data = []): TestResponse
    {
        return $this->json($method, "/api/agent/{$uri}", $data, [
            'Authorization' => 'Bearer test-token',
            'X-Client-Version' => '1.0.0',
        ]);
    }

    private function paidDocument(array $attributes = [], ?Order $order = null): Document
    {
        $order ??= Order::factory()->paid()->create(['machine_id' => $this->machine->id]);

        return Document::factory()->for($order)->create($attributes + ['state' => DocumentState::Ready]);
    }

    public function test_requests_need_a_valid_token_and_a_supported_version(): void
    {
        $this->getJson('/api/agent/jobs', ['Authorization' => 'Bearer nope', 'X-Client-Version' => '1.0.0'])->assertUnauthorized();
        $this->getJson('/api/agent/jobs', ['Authorization' => 'Bearer test-token', 'X-Client-Version' => '0.0.1'])
            ->assertStatus(426)->assertJsonPath('message', 'Update required');
    }

    public function test_a_burst_of_agent_calls_is_not_throttled(): void
    {
        // One order releases a burst: poller wake, UI refreshes, download, started, progress, printed.
        foreach (range(1, 30) as $ignored) {
            $this->agent('GET', 'readiness')->assertOk();
        }
    }

    public function test_the_order_list_day_starts_at_midnight_india_time(): void
    {
        $this->travelTo(Carbon::parse('2026-12-14 00:30', 'Asia/Kolkata'));
        $lastNight = Order::factory()->for($this->machine)->create([
            'status' => OrderStatus::Completed, 'created_at' => Carbon::parse('2026-12-13 23:00', 'Asia/Kolkata'),
        ]);
        $afterMidnight = Order::factory()->for($this->machine)->create([
            'status' => OrderStatus::Completed, 'created_at' => Carbon::parse('2026-12-14 00:10', 'Asia/Kolkata'),
        ]);

        $listed = collect($this->agent('GET', 'orders')->assertOk()->json('orders'))->pluck('orderId');

        $this->assertContains($afterMidnight->id, $listed);
        $this->assertNotContains($lastNight->id, $listed);
    }

    public function test_another_shops_order_is_not_found(): void
    {
        $other = Document::factory()->create(['state' => DocumentState::Ready]);

        $this->agent('GET', "orders/{$other->order_id}")->assertNotFound();
        $this->agent('POST', "orders/{$other->order_id}/documents/{$other->id}/started")->assertNotFound();
        $this->agent('GET', 'orders/not-a-uuid')->assertNotFound();
    }

    public function test_job_list_follows_the_selection_rules(): void
    {
        $first = Order::factory()->paid()->create(['machine_id' => $this->machine->id, 'paid_at' => now()->subMinute()]);
        $second = $this->paidDocument(['position' => 2], $first);
        $firstDoc = $this->paidDocument(['position' => 1, 'printer_name' => 'Colour A3'], $first);
        $later = $this->paidDocument();
        Document::factory()->for(Order::factory()->create(['machine_id' => $this->machine->id]))->create();
        $this->paidDocument(['state' => DocumentState::Printed]);

        $jobs = $this->agent('GET', 'jobs')->assertOk()->json();

        $this->assertSame([$firstDoc->id, $second->id, $later->id], array_column($jobs, 'docId'));
        $this->assertFalse($jobs[0]['held']);
        $this->assertSame('Colour A3', $jobs[0]['printerName']);
        $this->assertArrayNotHasKey('printerName', $jobs[1]);
        $this->assertSame(['color' => 'bw', 'copies' => 1, 'sides' => 'single', 'pageRange' => null, 'separatorsBefore' => 1, 'separatorsAfter' => 1], $jobs[1]['settings']);
    }

    public function test_jobs_carry_the_shops_separator_sheets(): void
    {
        $this->machine->update(['separators_before' => 0, 'separators_after' => 2]);
        $this->paidDocument();

        $settings = $this->agent('GET', 'jobs')->assertOk()->json('0.settings');

        $this->assertSame([0, 2], [$settings['separatorsBefore'], $settings['separatorsAfter']]);
    }

    public function test_a_closed_shop_lists_only_work_already_started(): void
    {
        $this->machine->forceFill(['open' => false])->save();
        $this->paidDocument();
        $started = $this->paidDocument(['state' => DocumentState::Failed]);

        $this->assertSame([$started->id], array_column($this->agent('GET', 'jobs')->json(), 'docId'));
    }

    public function test_status_calls_move_forward_and_ignore_late_ones(): void
    {
        Queue::fake([DeleteDocumentFile::class]);
        $doc = $this->paidDocument();
        $base = "orders/{$doc->order_id}/documents/{$doc->id}";

        $this->agent('POST', "{$base}/started")->assertOk();
        $this->agent('POST', "{$base}/progress", ['pagesPrinted' => 3, 'totalPages' => 7])->assertOk();
        $this->agent('POST', "{$base}/progress", ['pagesPrinted' => 1, 'totalPages' => 7])->assertOk();
        $this->assertSame(3, $doc->refresh()->pages_printed);
        $this->assertSame(DocumentState::Printing, $doc->state);

        $this->agent('POST', "{$base}/printed", ['pages' => 5, 'printerName' => 'Office'])->assertOk();
        $this->agent('POST', "{$base}/printed", ['pages' => 5])->assertOk();
        $this->agent('POST', "{$base}/progress", ['pagesPrinted' => 9, 'totalPages' => 9])->assertOk();

        $doc->refresh();
        $this->assertSame(DocumentState::Printed, $doc->state);
        $this->assertSame(5, $doc->printed_pages);
        $this->assertNull($doc->path);
        $this->assertSame(OrderStatus::Completed, $doc->order->status);
        Queue::assertPushed(DeleteDocumentFile::class, 1);
    }

    public function test_failure_reason_is_stored_and_cleared_by_the_next_start(): void
    {
        $doc = $this->paidDocument();
        $base = "orders/{$doc->order_id}/documents/{$doc->id}";

        $this->agent('POST', "{$base}/failed", ['reason' => 'Printer is out of paper'])->assertOk();
        $this->assertSame('Printer is out of paper', $doc->refresh()->reason);

        $this->agent('POST', "{$base}/started")->assertOk();
        $this->assertNull($doc->refresh()->reason);
        $this->assertSame(DocumentState::Started, $doc->state);
    }

    public function test_mark_paid_releases_documents_and_pushes_to_the_shop(): void
    {
        Event::fake([ShopChanged::class]);
        $order = Order::factory()->create(['machine_id' => $this->machine->id]);
        $doc = Document::factory()->for($order)->create();

        $this->agent('POST', "orders/{$order->id}/paid")->assertOk()->assertJsonPath('status', 'paid');

        $this->assertSame(DocumentState::Ready, $doc->refresh()->state);
        Event::assertDispatched(ShopChanged::class, fn (ShopChanged $e): bool => $e->machineId === $this->machine->id);
    }

    public function test_cancel_deletes_files_and_cancels_documents(): void
    {
        Queue::fake([DeleteDocumentFile::class]);
        $doc = $this->paidDocument();

        $this->agent('POST', "orders/{$doc->order_id}/cancel")->assertOk()->assertJsonPath('status', 'cancelled');

        $this->assertSame(DocumentState::Cancelled, $doc->refresh()->state);
        $this->assertNull($doc->path);
        Queue::assertPushed(DeleteDocumentFile::class);
    }

    public function test_file_download_streams_bytes_with_their_hash(): void
    {
        Storage::fake('minio');
        $doc = $this->paidDocument(['path' => 'documents/a.bin', 'sha256' => hash('sha256', '%PDF-1.4')]);
        Storage::disk('minio')->put('documents/a.bin', '%PDF-1.4');

        $response = $this->agent('GET', "orders/{$doc->order_id}/documents/{$doc->id}/file")->assertOk();

        $this->assertSame($doc->sha256, $response->headers->get('X-Content-SHA256'));
        $this->assertSame('%PDF-1.4', $response->streamedContent());
    }

    public function test_printer_sync_keeps_operator_flags_and_marks_missing_printers(): void
    {
        $known = Printer::factory()->create(['machine_id' => $this->machine->id, 'name' => 'Office', 'color' => false]);
        Printer::factory()->create(['machine_id' => $this->machine->id, 'name' => 'Gone']);

        $this->agent('POST', 'printers', ['printers' => [
            ['name' => 'Office', 'number' => 2, 'color' => true],
            ['name' => 'Microsoft Print to PDF', 'number' => 1, 'enabled' => false],
        ]])->assertOk()->assertJsonCount(3);

        $this->assertFalse($known->refresh()->color);
        $this->assertSame(2, $known->number);
        $this->assertFalse($this->machine->printers()->where('name', 'Gone')->value('seen'));
        $this->assertFalse($this->machine->printers()->where('name', 'Microsoft Print to PDF')->value('enabled'));
    }

    public function test_shop_opens_only_when_ready(): void
    {
        $this->agent('POST', 'open', ['open' => true])->assertStatus(409);

        Printer::factory()->create(['machine_id' => $this->machine->id]);

        $this->agent('GET', 'readiness')->assertJson(['ready' => true, 'missing' => []]);
        $this->agent('POST', 'open', ['open' => true])->assertOk()->assertJson(['open' => true]);
    }

    public function test_a_machine_may_only_subscribe_to_its_own_shop_channel(): void
    {
        config([
            'broadcasting.default' => 'pusher',
            'broadcasting.connections.pusher.key' => 'key',
            'broadcasting.connections.pusher.secret' => 'secret',
            'broadcasting.connections.pusher.app_id' => '1',
        ]);
        require base_path('routes/channels.php'); // channels were registered on the null driver at boot
        $headers = ['Authorization' => 'Bearer test-token'];

        $this->postJson('/api/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => "private-shop.{$this->machine->id}"], $headers)
            ->assertOk()->assertJsonStructure(['auth']);
        $this->postJson('/api/broadcasting/auth', ['socket_id' => '1.1', 'channel_name' => 'private-shop.someone-else'], $headers)
            ->assertForbidden();
    }
}
