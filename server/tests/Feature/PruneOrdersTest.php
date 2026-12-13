<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\DocumentState;
use App\Enums\OrderStatus;
use App\Jobs\DeleteDocumentFile;
use App\Models\Document;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PruneOrdersTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_cancels_stale_unpaid_orders_but_never_drops_paid_work(): void
    {
        Queue::fake([DeleteDocumentFile::class]);
        $unpaid = Document::factory()->create(['created_at' => now()->subDays(2)]);
        $unpaid->order->forceFill(['created_at' => now()->subDays(2)])->save();
        $paidWaiting = Document::factory()->for(Order::factory()->paid()->create(['created_at' => now()->subDays(5)]))
            ->create(['state' => DocumentState::Ready]);
        $printedLeftover = Document::factory()->create(['state' => DocumentState::Printed]);

        $this->artisan('print:prune')->assertSuccessful();

        $this->assertSame(OrderStatus::Cancelled, $unpaid->order->refresh()->status);
        $this->assertSame(DocumentState::Ready, $paidWaiting->refresh()->state);
        $this->assertNotNull($paidWaiting->path);
        $this->assertNull($printedLeftover->refresh()->path);
        Queue::assertPushed(DeleteDocumentFile::class, 2);
    }
}
