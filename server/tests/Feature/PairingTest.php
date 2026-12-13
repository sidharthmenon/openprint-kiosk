<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\IssuePairingCode;
use App\Models\Machine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PairingTest extends TestCase
{
    use RefreshDatabase;

    private function issueCode(Machine $machine): string
    {
        return app(IssuePairingCode::class)($machine);
    }

    public function test_a_valid_code_pairs_once_and_stores_only_the_token_hash(): void
    {
        $machine = Machine::factory()->create();
        $code = $this->issueCode($machine);
        $this->assertSame("Code {$code} (waiting to pair)", $machine->refresh()->statusLabel());

        $response = $this->postJson('/api/pair', ['code' => $code])->assertOk()
            ->assertJsonPath('machineId', $machine->id)
            ->assertJsonStructure(['token', 'machineId', 'shop' => ['businessName', 'shopUrl', 'pusher' => ['key', 'host', 'port', 'tls']]]);

        $token = $response->json('token');
        $machine->refresh();
        $this->assertSame(hash('sha256', $token), $machine->token_hash);
        $this->assertNull($machine->pairing_code);
        $this->assertStringStartsWith('Signed in', $machine->statusLabel());

        $this->postJson('/api/pair', ['code' => $code])->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'That code is wrong or has expired');
    }

    public function test_an_expired_code_is_refused(): void
    {
        $code = $this->issueCode(Machine::factory()->create());
        $this->travel(31)->minutes();

        $this->postJson('/api/pair', ['code' => $code])->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'That code is wrong or has expired');
    }

    public function test_the_code_must_be_exactly_six_digits(): void
    {
        foreach (['12345', '1234567', 'abcdef', ''] as $bad) {
            $this->postJson('/api/pair', ['code' => $bad])->assertStatus(422)->assertJsonValidationErrors('code');
        }
    }

    public function test_each_ip_gets_five_tries_a_minute(): void
    {
        foreach (range(1, 5) as $_) {
            $this->postJson('/api/pair', ['code' => '000000'])->assertStatus(422);
        }

        $this->postJson('/api/pair', ['code' => '000000'])->assertStatus(429);
    }

    public function test_make_code_signs_the_old_pc_out(): void
    {
        $machine = Machine::factory()->create();
        $token = $this->postJson('/api/pair', ['code' => $this->issueCode($machine)])->json('token');
        $headers = ['Authorization' => "Bearer {$token}", 'X-Client-Version' => '1.0.0'];

        $this->getJson('/api/agent/jobs', $headers)->assertOk();

        $this->issueCode($machine);
        $this->app['auth']->forgetGuards(); // each real request boots a fresh guard

        $this->getJson('/api/agent/jobs', $headers)->assertUnauthorized();
    }

    public function test_pc_sign_out_forgets_the_token(): void
    {
        $machine = Machine::factory()->paired()->create();
        $headers = ['Authorization' => 'Bearer test-token', 'X-Client-Version' => '1.0.0'];

        $this->postJson('/api/agent/sign-out', [], $headers)->assertOk();

        $this->assertSame('Not signed in', $machine->refresh()->statusLabel());
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/agent/jobs', $headers)->assertUnauthorized();
    }
}
