<?php
// Propósito: Declara un endpoint HTTP y lo conecta con middleware y una acción controladora.

use App\Http\Controllers\Supplies\SupplyController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->prefix('v1')->name('api.v1.')->group(function () {
    Route::get('/supplies/shipments', [SupplyController::class, 'index'])
        ->defaults('screen', 'shipments')->name('supplies.shipments.index');
    Route::get('/supplies/shipments/{shipmentPublicId}', [SupplyController::class, 'shipmentDetail'])
        ->middleware('record.context:remesas,shipmentPublicId')->name('supplies.shipments.show');
    Route::post('/supplies/shipments/{shipmentPublicId}/details/{detailId}/resolve', [SupplyController::class, 'resolveReceipt'])
        ->whereNumber('detailId')->middleware('record.context:remesas,shipmentPublicId,update')->name('supplies.shipments.resolve');
    Route::get('/supplies/requests', [SupplyController::class, 'index'])
        ->defaults('screen', 'requests')->name('supplies.requests.index');
    Route::get('/supplies/requests/{requestPublicId}', [SupplyController::class, 'requestDetail'])
        ->middleware('record.context:reposiciones,requestPublicId')->name('supplies.requests.show');
    Route::get('/supplies/requests/{requestId}/receipt-lines', [SupplyController::class, 'receiptRequestLines'])
        ->whereNumber('requestId')->name('supplies.requests.receipt-lines');
    Route::get('/supplies/options/request', [SupplyController::class, 'index'])
        ->defaults('screen', 'request-create')->name('supplies.requests.options');
    Route::get('/supplies/options/receive', [SupplyController::class, 'index'])
        ->defaults('screen', 'receive')->name('supplies.receive.options');
    Route::get('/supplies/products/search', [SupplyController::class, 'searchRequestProducts'])
        ->middleware('throttle:60,1')->name('supplies.products.search');
    Route::post('/supplies/requests', [SupplyController::class, 'storeRequest'])->name('supplies.requests.store');
    Route::post('/supplies/shipments', [SupplyController::class, 'receive'])->name('supplies.shipments.store');
});
