<?php
// Propósito: Declara un endpoint HTTP y lo conecta con middleware y una acción controladora.

use App\Http\Controllers\Alerts\AlertController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->prefix('v1')->name('api.v1.')->group(function () {
    Route::get('/alerts/map', [AlertController::class, 'index'])->name('alerts.map');
    Route::get('/alerts/history', [AlertController::class, 'history'])->name('alerts.history');
    Route::get('/alerts/{alertPublicId}', [AlertController::class, 'show'])->middleware('record.context:alertas,alertPublicId')->name('alerts.show');
    Route::post('/alerts/{alertPublicId}/replenish', [AlertController::class, 'replenish'])->middleware('record.context:alertas,alertPublicId,update')->name('alerts.replenish');
    Route::get('/alerts/{alertPublicId}/expiry-withdrawal', [AlertController::class, 'requestExpiryWithdrawal'])->middleware('record.context:alertas,alertPublicId,update')->name('alerts.expiry-withdrawal');
    Route::patch('/alerts/{alertPublicId}/assign', [AlertController::class, 'assign'])->middleware('record.context:alertas,alertPublicId,update')->name('alerts.assign');
    Route::patch('/alerts/{alertPublicId}/acknowledge', [AlertController::class, 'acknowledge'])->middleware('record.context:alertas,alertPublicId,update')->name('alerts.acknowledge');
    Route::post('/alerts/{alertPublicId}/follow', [AlertController::class, 'follow'])->middleware('record.context:alertas,alertPublicId,update')->name('alerts.follow');
});
