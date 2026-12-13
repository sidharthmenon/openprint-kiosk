<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Events\ShopChanged;
use App\Http\Controllers\Controller;
use App\Http\Requests\OpenShopRequest;
use App\Http\Resources\ShopResource;
use App\Models\Machine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AgentController extends Controller
{
    public function heartbeat(Request $request): JsonResponse
    {
        $this->machine($request)->forceFill([
            'last_heartbeat_at' => now(),
            'client_version' => $request->header('X-Client-Version'),
        ])->save();

        return response()->json((object) []);
    }

    public function shop(Request $request): ShopResource
    {
        return ShopResource::make($this->machine($request));
    }

    public function readiness(Request $request): JsonResponse
    {
        $missing = $this->machine($request)->readinessMissing();

        return response()->json(['ready' => $missing === [], 'missing' => $missing]);
    }

    public function open(OpenShopRequest $request): JsonResponse
    {
        $machine = $this->machine($request);
        $open = $request->boolean('open');
        $missing = $machine->readinessMissing();

        if ($open && $missing !== []) {
            return response()->json(['message' => 'Shop is not ready: '.implode(', ', $missing)], 409);
        }

        $machine->forceFill(['open' => $open])->save();
        ShopChanged::dispatch($machine->id);

        return response()->json(['open' => $open]);
    }

    public function signOut(Request $request): JsonResponse
    {
        $this->machine($request)->forceFill(['token_hash' => null, 'open' => false])->save();

        return response()->json((object) []);
    }

    private function machine(Request $request): Machine
    {
        return $request->user('machine');
    }
}
