<?php

use App\Http\Controllers\Api\AgentController;
use App\Http\Controllers\Api\DocumentEventController;
use App\Http\Controllers\Api\JobController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PairController;
use App\Http\Controllers\Api\PrinterController;
use App\Http\Controllers\Api\RazorpayWebhookController;
use App\Models\Order;
use App\Models\Printer;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

Route::post('pair', PairController::class)->middleware('throttle:pair');
Route::post('razorpay/webhook', RazorpayWebhookController::class);

// Orders and printers resolve only within the authenticated machine; anything else is 404 (API-05).
Route::bind('agentOrder', fn (string $id): Order => Str::isUuid($id)
    ? Order::query()->where('machine_id', Auth::guard('machine')->id())->findOrFail($id)
    : abort(404));

Route::bind('agentPrinter', fn (string $id): Printer => Str::isUuid($id)
    ? Printer::query()->where('machine_id', Auth::guard('machine')->id())->findOrFail($id)
    : abort(404));

Route::prefix('agent')->middleware(['auth:machine', 'throttle:machine', 'client.version'])->group(function () {
    Route::post('heartbeat', [AgentController::class, 'heartbeat']);
    Route::get('shop', [AgentController::class, 'shop']);
    Route::get('readiness', [AgentController::class, 'readiness']);
    Route::post('open', [AgentController::class, 'open']);
    Route::post('sign-out', [AgentController::class, 'signOut']);

    Route::get('jobs', [JobController::class, 'index']);

    Route::get('printers', [PrinterController::class, 'index']);
    Route::post('printers', [PrinterController::class, 'store']);
    Route::patch('printers/{agentPrinter}', [PrinterController::class, 'update']);

    Route::get('orders', [OrderController::class, 'index']);
    Route::get('orders/{agentOrder}', [OrderController::class, 'show']);
    Route::post('orders/{agentOrder}/paid', [OrderController::class, 'paid']);
    Route::post('orders/{agentOrder}/cancel', [OrderController::class, 'cancel']);

    Route::scopeBindings()->group(function () {
        Route::get('orders/{agentOrder}/documents/{document}/file', [JobController::class, 'file']);
        Route::post('orders/{agentOrder}/documents/{document}/{event}', DocumentEventController::class)
            ->whereIn('event', ['started', 'progress', 'printed', 'failed', 'missing']);
    });
});
