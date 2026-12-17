<?php
// Propósito: Declara un endpoint HTTP y lo conecta con middleware y una acción controladora.

use App\Http\Controllers\Prescriptions\PrescriptionController;
use App\Http\Controllers\Prescriptions\PrescriptionCreationController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->prefix('v1')->group(function () {
    Route::get('/prescriptions', [PrescriptionController::class, 'index'])
        ->defaults('screen', 'list')->name('api.v1.prescriptions.index');
    Route::get('/prescriptions/options', [PrescriptionController::class, 'index'])
        ->defaults('screen', 'create')->name('api.v1.prescriptions.options');
    Route::get('/prescriptions/products', [PrescriptionController::class, 'searchProducts'])
        ->middleware('throttle:60,1')->name('api.v1.prescriptions.products');
    Route::get('/prescriptions/{prescriptionPublicId}/print', [PrescriptionController::class, 'print'])
        ->middleware('record.context:recetas,prescriptionPublicId')->name('api.v1.prescriptions.print');
    Route::post('/prescriptions/patients/{patientPublicId}', [PrescriptionCreationController::class, 'store'])
        ->middleware('record.context:pacientes,patientPublicId,create')->name('api.v1.prescriptions.store');
});
