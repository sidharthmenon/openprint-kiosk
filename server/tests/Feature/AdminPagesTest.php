<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PaymentMode;
use App\Livewire\Admin\Shop\ShopPage;
use App\Models\Document;
use App\Models\Machine;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AdminPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_shop_and_order_lists_render(): void
    {
        $this->seed(PermissionSeeder::class);
        $admin = User::factory()->create()->assignRole('super');
        $order = Document::factory()->create()->order;

        $this->actingAs($admin)->get('/admin/shops')->assertOk()->assertSee($order->machine->business_name);
        $this->actingAs($admin)->get('/admin/orders')->assertOk()->assertSee($order->pickup_code);
    }

    public function test_a_free_shop_saves_without_prices(): void
    {
        $this->seed(PermissionSeeder::class);
        $this->actingAs(User::factory()->create()->assignRole('super'));

        Livewire::test(ShopPage::class)
            ->callAction(TestAction::make('create')->table(), ['business_name' => 'Library desk', 'free_printing' => true])
            ->assertHasNoFormErrors();

        $shop = Machine::query()->sole();
        $this->assertTrue($shop->free_printing);
        $this->assertNull($shop->pricing);
        $this->assertNotContains('pricing', $shop->readinessMissing());
    }

    public function test_a_shop_can_take_payment_online(): void
    {
        $this->seed(PermissionSeeder::class);
        $this->actingAs(User::factory()->create()->assignRole('super'));
        $prices = ['bw_single' => 2, 'bw_double' => 3, 'color_single' => 10, 'color_double' => 18];

        Livewire::test(ShopPage::class)
            ->callAction(TestAction::make('create')->table(), ['business_name' => 'Hostel desk', 'payment_mode' => 'online', 'pricing' => $prices])
            ->assertHasNoFormErrors();

        $shop = Machine::query()->sole();
        $this->assertSame(PaymentMode::Online, $shop->payment_mode);
        $this->assertSame(200, $shop->priceFor('bw', 'single'));
    }

    public function test_separator_sheets_are_set_per_shop_from_0_to_3(): void
    {
        $this->seed(PermissionSeeder::class);
        $this->actingAs(User::factory()->create()->assignRole('super'));
        $create = fn (array $data) => Livewire::test(ShopPage::class)
            ->callAction(TestAction::make('create')->table(), ['business_name' => 'Print desk', 'free_printing' => true, ...$data]);

        $create(['separators_before' => 4])->assertHasFormErrors(['separators_before']);
        $this->assertSame(0, Machine::query()->count());

        $create(['separators_before' => 0, 'separators_after' => 3])->assertHasNoFormErrors();
        $shop = Machine::query()->sole();
        $this->assertSame([0, 3], [$shop->separators_before, $shop->separators_after]);
    }

    public function test_admin_pages_do_not_subscribe_to_a_private_user_channel(): void
    {
        $this->seed(PermissionSeeder::class);

        // Filament's notifications would ask /broadcasting/auth, which only exists for shop PCs.
        $this->actingAs(User::factory()->create()->assignRole('super'))
            ->get('/admin/shops')
            ->assertOk()
            ->assertDontSee('Echo.private', false);
    }
}
