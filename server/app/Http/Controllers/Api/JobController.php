<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\JobResource;
use App\Models\Document;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class JobController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $jobs = Document::query()->jobsFor($request->user('machine'))->limit(50)->get();

        return JobResource::collection($jobs);
    }

    // Streamed through the app (no presigned redirect) so the Bearer token never follows a redirect.
    public function file(Order $agentOrder, Document $document): StreamedResponse
    {
        abort_if($document->path === null, 404, 'File is no longer available');

        return Storage::disk(config('print.disk'))->download($document->path, 'document.bin', [
            'Content-Type' => 'application/octet-stream',
            'X-Content-SHA256' => $document->sha256,
        ]);
    }
}
