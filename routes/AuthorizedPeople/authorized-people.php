<?php
// Propósito: Declara un endpoint HTTP y lo conecta con middleware y una acción controladora.

use App\Http\Controllers\AuthorizedPeople\AuthorizedPersonController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->prefix('v1')->group(function () {
    Route::get('/authorized-people/options', [AuthorizedPersonController::class, 'index'])->defaults('screen', 'create')->name('api.v1.authorized-people.create');
    Route::get('/authorized-people', [AuthorizedPersonController::class, 'index'])->defaults('screen', 'list')->name('api.v1.authorized-people.index');
    Route::post('/authorized-people', [AuthorizedPersonController::class, 'store'])->name('api.v1.authorized-people.store');
    Route::get('/authorized-people/{authorizedPersonPublicId}', [AuthorizedPersonController::class, 'edit'])->middleware('record.context:personas_autorizadas,authorizedPersonPublicId')->name('api.v1.authorized-people.edit');
    Route::put('/authorized-people/{authorizedPersonPublicId}', [AuthorizedPersonController::class, 'update'])->middleware('record.context:personas_autorizadas,authorizedPersonPublicId,update')->name('api.v1.authorized-people.update');
    Route::patch('/authorized-people/{authorizedPersonPublicId}/status', [AuthorizedPersonController::class, 'toggle'])->middleware('record.context:personas_autorizadas,authorizedPersonPublicId,update')->name('api.v1.authorized-people.toggle');
});
