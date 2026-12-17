<?php
// Propósito: Declara un endpoint HTTP y lo conecta con middleware y una acción controladora.

use App\Http\Controllers\Dispensations\DispensationController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->prefix('v1')->group(function () {
    Route::get('/dispensations', [DispensationController::class, 'index'])
        ->defaults('screen', 'create')->name('api.v1.dispensations.options');
    Route::get('/dispensations/deliveries', [DispensationController::class, 'index'])
        ->defaults('screen', 'deliveries')->name('api.v1.dispensations.index');
    Route::get('/dispensations/patients/{patientPublicId}/options', [DispensationController::class, 'patientOptions'])
        ->middleware('record.context:pacientes,patientPublicId')->name('api.v1.dispensations.patient-options');
    Route::get('/dispensations/products', [DispensationController::class, 'searchProducts'])
        ->middleware('throttle:60,1')->name('api.v1.dispensations.products');
    Route::post('/dispensations/patients/{patientPublicId}', [DispensationController::class, 'store'])
        ->middleware('record.context:pacientes,patientPublicId,create')->name('api.v1.dispensations.store');
});
