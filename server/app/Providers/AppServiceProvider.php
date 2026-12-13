<?php

namespace App\Providers;

use App\Models\Machine;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentColor;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        FilamentColor::register([
            'primary' => Color::Zinc,
            'gray' => Color::Zinc,
            'danger' => Color::Red,
            'success' => Color::Emerald,
            'warning' => Color::Amber,
            'info' => Color::Sky,
        ]);

        // Re-check auth.session on Livewire updates, so a password reset also ends sessions inside admin pages.
        Livewire::addPersistentMiddleware([AuthenticateSession::class]);

        // The agent API returns bare JSON (SRS 9), not {"data": ...}.
        JsonResource::withoutWrapping();

        $this->configureShopMachines();
    }

    private function configureShopMachines(): void
    {
        // Shop PCs send `Authorization: Bearer <token>`; only the token's sha256 is stored.
        Auth::viaRequest('machine-token', function (Request $request): ?Machine {
            $token = $request->bearerToken();

            return $token ? Machine::query()->where('token_hash', hash('sha256', $token))->first() : null;
        });

        // 5 pairing tries a minute per IP and 30 site-wide: guessing 1 of a million codes in 30 minutes is impractical.
        RateLimiter::for('pair', fn (Request $request): array => [
            Limit::perMinute(5)->by('pair-ip:'.$request->ip()),
            Limit::perMinute(30)->by('pair-all'),
        ]);

        // NFR-S7: 10 requests a second per machine, averaged over a minute: one order's
        // burst (poller wake, UI refreshes, download, status reports) must not be refused.
        RateLimiter::for('machine', fn (Request $request): Limit => Limit::perMinute(600)
            ->by('machine:'.($request->user('machine')?->getAuthIdentifier() ?? $request->ip())));
    }
}
