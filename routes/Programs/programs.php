<?php
// Propósito: Declara un endpoint HTTP y lo conecta con middleware y una acción controladora.

use App\Http\Controllers\Programs\HealthProgramController;
use App\Http\Controllers\Programs\HealthProgramEnrollmentController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->prefix('v1')->group(function () {
    Route::get('/programs/options', [HealthProgramController::class, 'index'])->defaults('screen', 'create')->name('api.v1.programs.create');
    Route::get('/programs/products', [HealthProgramController::class, 'productOptions'])->name('api.v1.programs.products');
    Route::get('/programs/affiliations', [HealthProgramController::class, 'index'])->defaults('screen', 'affiliations')->name('api.v1.programs.affiliations.index');
    Route::get('/programs', [HealthProgramController::class, 'index'])->defaults('screen', 'programs')->name('api.v1.programs.index');
    Route::get('/programs/{programPublicId}/enrollment-options', [HealthProgramEnrollmentController::class, 'options'])->name('api.v1.programs.enrollment-options');
    Route::post('/programs', [HealthProgramController::class, 'store'])->name('api.v1.programs.store');
    Route::get('/programs/{programPublicId}', [HealthProgramController::class, 'show'])->middleware('record.context:programas,programPublicId')->name('api.v1.programs.edit');
    Route::put('/programs/{programPublicId}', [HealthProgramController::class, 'update'])->middleware('record.context:programas,programPublicId,update')->name('api.v1.programs.update');
    Route::patch('/programs/{programPublicId}/status', [HealthProgramController::class, 'toggle'])->middleware('record.context:programas,programPublicId,update')->name('api.v1.programs.toggle');
});
