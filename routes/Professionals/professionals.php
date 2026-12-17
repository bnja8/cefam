<?php
// Propósito: Declara un endpoint HTTP y lo conecta con middleware y una acción controladora.

use App\Http\Controllers\Professionals\ProfessionalController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->prefix('v1')->group(function () {
    Route::get('/professionals/options', [ProfessionalController::class, 'index'])->defaults('screen', 'create')->name('api.v1.professionals.create');
    Route::get('/professionals', [ProfessionalController::class, 'index'])->defaults('screen', 'list')->name('api.v1.professionals.index');
    Route::post('/professionals', [ProfessionalController::class, 'store'])->name('api.v1.professionals.store');
    Route::get('/professionals/{professionalPublicId}', [ProfessionalController::class, 'edit'])
        ->middleware('record.context:personal,professionalPublicId')->name('api.v1.professionals.edit');
    Route::put('/professionals/{professionalPublicId}', [ProfessionalController::class, 'update'])
        ->middleware('record.context:personal,professionalPublicId')->name('api.v1.professionals.update');
    Route::patch('/professionals/{professionalPublicId}/status', [ProfessionalController::class, 'toggle'])
        ->middleware('record.context:personal,professionalPublicId')->name('api.v1.professionals.toggle');
});
