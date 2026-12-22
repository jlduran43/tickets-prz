<?php
use App\Http\Controllers\MobileControlController;
use Illuminate\Support\Facades\Route;
Route::prefix('v1/control')->group(function () {
    Route::post('login', [MobileControlController::class, 'login'])->middleware('throttle:10,1');
    Route::middleware(['auth:sanctum','throttle:120,1'])->group(function () {
        Route::get('keys', [MobileControlController::class, 'keys']);
        Route::post('logout', [MobileControlController::class, 'logout']);
        Route::post('offline/preparar', [MobileControlController::class, 'permit']);
        Route::post('tickets/validar', [MobileControlController::class, 'validateTicket']);
        Route::post('tickets/sync', [MobileControlController::class, 'sync']);
        Route::get('historial', [MobileControlController::class, 'history']);
    });
});
