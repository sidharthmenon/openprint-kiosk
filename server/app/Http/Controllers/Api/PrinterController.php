<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Actions\SyncPrinters;
use App\Http\Controllers\Controller;
use App\Http\Requests\SyncPrintersRequest;
use App\Http\Requests\UpdatePrinterRequest;
use App\Http\Resources\PrinterResource;
use App\Models\Printer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PrinterController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return PrinterResource::collection($request->user('machine')->printers()->get());
    }

    public function store(SyncPrintersRequest $request, SyncPrinters $sync): AnonymousResourceCollection
    {
        return PrinterResource::collection($sync($request->user('machine'), $request->validated('printers')));
    }

    public function update(UpdatePrinterRequest $request, Printer $agentPrinter): PrinterResource
    {
        $agentPrinter->update($request->validated());

        return PrinterResource::make($agentPrinter);
    }
}
