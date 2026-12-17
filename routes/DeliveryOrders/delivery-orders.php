<?php
// Propósito: Declara un endpoint HTTP y lo conecta con middleware y una acción controladora.

use App\Http\Controllers\DeliveryOrders\DeliveryOrderController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->prefix('v1')->group(function () {
    Route::get('/delivery-orders/{orderPublicId}', [DeliveryOrderController::class, 'show'])
        ->middleware('record.context:entregas,orderPublicId')->name('api.v1.delivery-orders.show');
    Route::get('/delivery-orders/{orderPublicId}/labels', [DeliveryOrderController::class, 'labels'])
        ->middleware('record.context:entregas,orderPublicId')->name('api.v1.delivery-orders.labels');
    Route::get('/delivery-orders/{orderPublicId}/details/{detailPublicId}/label', [DeliveryOrderController::class, 'label'])
        ->middleware('record.context:entregas,orderPublicId')->name('api.v1.delivery-orders.label');
});
