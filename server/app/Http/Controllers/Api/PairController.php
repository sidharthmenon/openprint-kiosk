<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\PairMachine;
use App\Http\Controllers\Controller;
use App\Http\Requests\PairRequest;
use App\Http\Resources\ShopResource;
use Illuminate\Http\JsonResponse;

class PairController extends Controller
{
    public function __invoke(PairRequest $request, PairMachine $pair): JsonResponse
    {
        [$machine, $token] = $pair($request->validated('code'));

        return response()->json([
            'token' => $token,
            'machineId' => $machine->id,
            'shop' => ShopResource::make($machine),
        ]);
    }
}
