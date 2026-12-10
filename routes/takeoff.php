<?php

use App\Http\Controllers\Api\TakeoffController;
use App\Http\Middleware\UserAccessPermissionMiddleware;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| AI Takeoff Routes
|--------------------------------------------------------------------------
|
| PDF drawing -> OpenAI extraction -> code matching -> estimate transfer.
| Loaded by RouteServiceProvider under the /api prefix with the "api"
| middleware group, and protected exactly like the rest of the app API.
| See docs/ai-takeoff.md for the request/response contract.
|
*/

Route::middleware(['auth:app-api', UserAccessPermissionMiddleware::class, 'api.log'])
    ->prefix('/takeoff')
    ->group(function () {
        Route::get('/', [TakeoffController::class, 'index']);

        // Recent takeoffs grouped per estimate: one row per estimate with all its AI takeoff projects.
        Route::get('/by-estimate', [TakeoffController::class, 'byEstimate']);

        // The signed-in user's own API hit history (api_logs table).
        Route::get('/logs', [TakeoffController::class, 'logs']);

        // The signed-in user's OpenAI call history (openai_logs table). Add ?full=1 for prompt + raw answer.
        Route::get('/ai-logs', [TakeoffController::class, 'aiLogs']);

        // Simple one-shot flow: PDF in, new editable estimate (with codes) out.
        Route::post('/generate-estimate', [TakeoffController::class, 'generateEstimate']);

        // Review flow: upload, inspect/approve items, then transfer to an estimate.
        Route::post('/upload', [TakeoffController::class, 'upload']);
        Route::get('/{takeoff}', [TakeoffController::class, 'show']);
        Route::get('/{takeoff}/file', [TakeoffController::class, 'file']);
        Route::post('/{takeoff}/process', [TakeoffController::class, 'process']);
        Route::delete('/{takeoff}', [TakeoffController::class, 'destroy']);

        Route::get('/{takeoff}/items', [TakeoffController::class, 'items']);
        Route::post('/{takeoff}/items', [TakeoffController::class, 'storeItem']);
        Route::post('/{takeoff}/items/bulk', [TakeoffController::class, 'bulkItems']);
        // "Review quantities" screen: items[] = [{id, quantity, unit?}] saved in one call.
        Route::post('/{takeoff}/items/quantities', [TakeoffController::class, 'updateQuantities']);
        Route::post('/{takeoff}/items/{item}', [TakeoffController::class, 'updateItem']);
        Route::post('/{takeoff}/items/{item}/approve', [TakeoffController::class, 'approveItem']);
        Route::post('/{takeoff}/items/{item}/reject', [TakeoffController::class, 'rejectItem']);
        // Trash icon on the review grid: remove a row (not allowed once transferred to the estimate).
        Route::delete('/{takeoff}/items/{item}', [TakeoffController::class, 'destroyItem']);
        // Several rows at once: body item_ids[] = [...]
        Route::delete('/{takeoff}/items', [TakeoffController::class, 'destroyItems']);

        Route::post('/{takeoff}/transfer', [TakeoffController::class, 'transfer']);
    });
