<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\ApplyDocumentEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\DocumentEventRequest;
use App\Models\Document;
use App\Models\Order;
use Illuminate\Http\JsonResponse;

/** started / progress / printed / failed / missing (SRS 5.3). */
class DocumentEventController extends Controller
{
    public function __invoke(
        DocumentEventRequest $request,
        ApplyDocumentEvent $apply,
        Order $agentOrder,
        Document $document,
        string $event,
    ): JsonResponse {
        $apply($document, $event, $request->validated());

        return response()->json((object) []);
    }
}
